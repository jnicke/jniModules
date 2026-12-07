<?php

declare(strict_types=1);

/**
 * jniHomebridgeRing (jniModules)
 *
 * Holt Ring-Geräte (homebridge-ring) aus Homebridge nach Symcon:
 * - Live-Verbindung zur Homebridge-Oberfläche (Config UI X) per WebSocket/socket.io
 *   -> Klingeln (Doorbell / Stateless Programmable Switch), Akkustand, Schlossstatus in Echtzeit
 * - Tür öffnen über die REST-API (LockTargetState = 0)
 * - zusätzlich regelmäßige REST-Abfrage als Rückfallebene
 *
 * Parent: Symcon WS-Client (wird automatisch angelegt und vom Modul konfiguriert).
 * Zum Öffnen muss in Homebridge die Zubehörsteuerung (früher "Insecure Mode") aktiv sein.
 */
class jniHomebridgeRing extends IPSModule
{
    private const WS_CLIENT_GUID = '{D68FD31F-0E90-7019-F16C-1949BD3079EF}';
    private const TX_GUID = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';
    private const NS = '/accessories';
    private const HTTP_TIMEOUT = 15;

    private const STATUS_ACTIVE = 102;
    private const STATUS_INACTIVE = 104;
    private const STATUS_LOGIN_FAILED = 201;
    private const STATUS_NOT_REACHABLE = 202;
    private const STATUS_NO_DEVICE = 203;

    public function Create()
    {
        //Never delete this line!
        parent::Create();

        $this->RegisterPropertyString('Host', 'http://192.168.1.168:8581');
        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyString('Manufacturer', 'Ring');
        $this->RegisterPropertyString('NameFilter', '');
        $this->RegisterPropertyInteger('DingSeconds', 10);
        $this->RegisterPropertyInteger('OpenResetSeconds', 3);
        $this->RegisterPropertyInteger('PollMinutes', 15);

        $this->RegisterAttributeString('Token', '');
        $this->RegisterAttributeInteger('TokenExpiry', 0);
        $this->RegisterAttributeString('LockUniqueId', '');
        $this->RegisterAttributeString('LastEvents', '{}');

        $this->RegisterTimer('Poll', 0, 'HBR_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Watchdog', 0, 'HBR_Watchdog($_IPS[\'TARGET\']);');
        $this->RegisterTimer('DingReset', 0, 'HBR_ResetDing($_IPS[\'TARGET\']);');
        $this->RegisterTimer('OpenReset', 0, 'HBR_ResetOpen($_IPS[\'TARGET\']);');

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function Destroy()
    {
        //Never delete this line!
        parent::Destroy();
    }

    public function ApplyChanges()
    {
        //Never delete this line!
        parent::ApplyChanges();

        $this->CreateProfiles();
        $this->MaintainVariables();
        $this->EnsureParent();
        $this->SetBuffer('Pending', '');
        $this->SetBuffer('Initial', '1');

        if (trim($this->ReadPropertyString('Username')) === '' || trim($this->ReadPropertyString('Host')) === '') {
            $this->SetTimerInterval('Poll', 0);
            $this->SetTimerInterval('Watchdog', 0);
            $this->ConfigureParent(false);
            $this->SetStatus(self::STATUS_INACTIVE);
            return;
        }

        $this->SetTimerInterval('Poll', max(1, $this->ReadPropertyInteger('PollMinutes')) * 60 * 1000);
        $this->SetTimerInterval('Watchdog', 60 * 1000);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->Connect(true);
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Open':
                if ($Value) {
                    $this->OpenDoor();
                } else {
                    $this->SetValue('Open', false);
                }
                break;
            default:
                throw new Exception('Ungültiger Ident: ' . $Ident);
        }
    }

    // ------------------------------------------------------------------
    // Öffentliche Funktionen
    // ------------------------------------------------------------------

    /**
     * Öffnet die Tür (HBR_OpenDoor).
     */
    public function OpenDoor(): bool
    {
        $uid = $this->ReadAttributeString('LockUniqueId');
        if ($uid === '') {
            $this->Update();
            $uid = $this->ReadAttributeString('LockUniqueId');
        }
        if ($uid === '') {
            $this->SetValue('LastStatus', $this->Now() . ' – kein Schloss (LockMechanism) gefunden');
            $this->SetValue('Open', false);
            return false;
        }

        $this->SetValue('Open', true);
        $res = $this->Api('PUT', '/api/accessories/' . rawurlencode($uid),
            ['characteristicType' => 'LockTargetState', 'value' => 0], $code);

        if ($code < 200 || $code >= 300) {
            $msg = is_array($res) ? ($res['message'] ?? json_encode($res)) : 'keine Antwort';
            if (is_array($msg)) {
                $msg = implode(', ', $msg);
            }
            $this->SetValue('LastStatus', $this->Now() . ' – Öffnen fehlgeschlagen (HTTP ' . $code . '): ' . $msg);
            $this->LogMessage('Öffnen fehlgeschlagen (HTTP ' . $code . '): ' . $msg . ' – Zubehörsteuerung in Homebridge aktiv?', KL_WARNING);
            $this->SetValue('Open', false);
            return false;
        }

        $this->SetValue('LastStatus', $this->Now() . ' – Tür geöffnet');
        $this->SetTimerInterval('OpenReset', max(1, $this->ReadPropertyInteger('OpenResetSeconds')) * 1000);
        return true;
    }

    /**
     * Liest alle Werte per REST (HBR_Update). Wird auch vom Timer als Rückfallebene genutzt.
     */
    public function Update(): bool
    {
        $res = $this->Api('GET', '/api/accessories', null, $code);
        if (!is_array($res) || !array_is_list($res)) {
            $this->SendDebug('Update', 'Abfrage fehlgeschlagen (HTTP ' . $code . ')', 0);
            return false;
        }
        return $this->ProcessServices($res, false);
    }

    /**
     * Gibt die gefundenen Ring-Services aus (HBR_ListServices) – für Einrichtung/Fehlersuche.
     */
    public function ListServices(): string
    {
        $res = $this->Api('GET', '/api/accessories', null, $code);
        if (!is_array($res) || !array_is_list($res)) {
            return 'Abfrage fehlgeschlagen (HTTP ' . $code . ')';
        }
        $lines = [];
        foreach ($this->FilterServices($res) as $svc) {
            $lines[] = sprintf('%s | %s | %s | %s',
                $svc['accessoryInformation']['Name'] ?? '?',
                $svc['serviceName'] ?? '?',
                $svc['type'] ?? '?',
                json_encode($svc['values'] ?? [], JSON_UNESCAPED_UNICODE));
        }
        return count($lines) > 0 ? implode("\n", $lines) : 'Keine passenden Services gefunden (Filter prüfen).';
    }

    /**
     * Baut die Live-Verbindung neu auf (HBR_Reconnect).
     */
    public function Reconnect(): void
    {
        $this->Connect(true);
    }

    public function Watchdog(): void
    {
        $last = (int) $this->GetBuffer('LastPacket');
        $parent = $this->GetParentId();
        $open = $parent > 0 && IPS_GetInstance($parent)['InstanceStatus'] === 102;

        // Token rechtzeitig erneuern (Homebridge-Sitzung läuft nach 8 h ab)
        if ($this->ReadAttributeInteger('TokenExpiry') < time() + 1800) {
            $this->SendDebug('Watchdog', 'Token läuft ab -> neu verbinden', 0);
            $this->Connect(true);
            return;
        }

        // Ping kommt alle 25 s – nach 90 s ohne Daten neu verbinden
        if (!$open || $last < time() - 90) {
            $this->SendDebug('Watchdog', 'Keine Daten seit ' . (time() - $last) . ' s -> neu verbinden', 0);
            $this->Connect(false);
        }
    }

    public function ResetDing(): void
    {
        $this->SetTimerInterval('DingReset', 0);
        $this->SetValue('Ding', false);
    }

    public function ResetOpen(): void
    {
        $this->SetTimerInterval('OpenReset', 0);
        $this->SetValue('Open', false);
    }

    // ------------------------------------------------------------------
    // Datenfluss (socket.io über WS-Client)
    // ------------------------------------------------------------------

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $packet = mb_convert_encoding((string) ($data['Buffer'] ?? ''), 'ISO-8859-1', 'UTF-8');
        $this->SetBuffer('LastPacket', (string) time());

        // Unvollständige (fragmentierte) Nachrichten zusammensetzen
        $pending = $this->GetBuffer('Pending');
        if ($pending !== '') {
            $packet = $pending . $packet;
            $this->SetBuffer('Pending', '');
        }

        $this->SendDebug('RX', strlen($packet) > 1000 ? substr($packet, 0, 1000) . ' …' : $packet, 0);

        if ($packet === '') {
            return '';
        }

        switch ($packet[0]) {
            case '0': // Engine.IO open -> Namespace verbinden
                $this->Send('40' . self::NS . ',' . json_encode(['token' => $this->ReadAttributeString('Token')]));
                return '';
            case '2': // Ping
                $this->Send('3');
                return '';
            case '1': // Close
                return '';
            case '4':
                break;
            default:
                return '';
        }

        if (!preg_match('#^4(\d)(?:(/[^,]*),)?(\d*)(.*)$#s', $packet, $m)) {
            return '';
        }
        $type = $m[1];
        $ns = $m[2] ?? '';
        $payload = $m[4];

        if ($ns !== self::NS) {
            return '';
        }

        switch ($type) {
            case '0': // Namespace verbunden
                $this->SetBuffer('Initial', '1');
                $this->Send('42' . self::NS . ',' . json_encode(['get-accessories']));
                return '';
            case '1': // Namespace getrennt
                $this->SendDebug('Socket', 'Namespace getrennt', 0);
                return '';
            case '4': // Verbindungsfehler im Namespace
                $this->SendDebug('Socket', 'Connect-Error: ' . $payload, 0);
                $this->Connect(true);
                return '';
            case '2': // Event
                $event = json_decode($payload, true);
                if (!is_array($event)) {
                    if (strlen($packet) < 4000000) {
                        $this->SetBuffer('Pending', $packet);
                    }
                    return '';
                }
                $this->HandleEvent((string) ($event[0] ?? ''), $event[1] ?? null);
                return '';
        }
        return '';
    }

    private function HandleEvent(string $name, $payload): void
    {
        switch ($name) {
            case 'accessories-data':
                if (is_array($payload)) {
                    $initial = $this->GetBuffer('Initial') === '1';
                    $this->SetBuffer('Initial', '0');
                    $this->ProcessServices($payload, !$initial);
                    $this->SetStatus(self::STATUS_ACTIVE);
                }
                break;
            case 'exception':
                $msg = is_array($payload) ? (string) ($payload['message'] ?? '') : '';
                $this->SendDebug('Socket', 'Exception: ' . json_encode($payload), 0);
                if (stripos($msg, 'Unauthorized') !== false) {
                    $this->Connect(true);
                }
                break;
            default:
                $this->SendDebug('Event', $name, 0);
        }
    }

    private function Send(string $text): void
    {
        if (!$this->HasActiveParent()) {
            return;
        }
        $this->SendDebug('TX', $text, 0);
        $this->SendDataToParent(json_encode([
            'DataID' => self::TX_GUID,
            'Buffer' => mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1'),
        ]));
    }

    // ------------------------------------------------------------------
    // Verarbeitung der Homebridge-Services
    // ------------------------------------------------------------------

    /**
     * @param bool $live true = Änderungsmeldung aus der Live-Verbindung (Klingel-Ereignisse auswerten)
     */
    private function ProcessServices(array $services, bool $live): bool
    {
        $found = false;
        $events = json_decode($this->ReadAttributeString('LastEvents'), true) ?: [];

        // Änderungsmeldungen enthalten nur die geänderten Services; eine komplette Liste
        // (z. B. nach Neuverbindung) ist kein Klingel-Ereignis.
        if ($live && count($services) > 5) {
            $live = false;
        }

        foreach ($this->FilterServices($services) as $svc) {
            $found = true;
            $type = (string) ($svc['type'] ?? '');
            $values = $svc['values'] ?? [];
            $uid = (string) ($svc['uniqueId'] ?? '');

            switch ($type) {
                case 'Battery':
                    if (isset($values['BatteryLevel'])) {
                        $this->SetValue('Battery', (int) $values['BatteryLevel']);
                    }
                    if (isset($values['StatusLowBattery'])) {
                        $this->SetValue('LowBattery', (int) $values['StatusLowBattery'] === 1);
                    }
                    if (isset($values['ChargingState'])) {
                        $this->SetValue('Charging', (int) $values['ChargingState'] === 1);
                    }
                    break;

                case 'LockMechanism':
                    if ($uid !== '' && $this->ReadAttributeString('LockUniqueId') !== $uid) {
                        $this->WriteAttributeString('LockUniqueId', $uid);
                    }
                    if (isset($values['LockCurrentState'])) {
                        $this->SetValue('LockState', (int) $values['LockCurrentState']);
                    }
                    break;

                case 'Doorbell':
                case 'StatelessProgrammableSwitch':
                    // Ereignis-Characteristic: nur Änderungsmeldungen der Live-Verbindung zählen.
                    // Doorbell und Stateless Switch melden dasselbe Klingeln -> 3 s entprellen.
                    if ($live && array_key_exists('ProgrammableSwitchEvent', $values) && $values['ProgrammableSwitchEvent'] !== null) {
                        $lastDing = $this->GetValue('LastDing');
                        if (time() - $lastDing > 3) {
                            $this->Ding($svc);
                        }
                    }
                    $events[$uid] = $values['ProgrammableSwitchEvent'] ?? null;
                    break;
            }
        }

        $this->WriteAttributeString('LastEvents', json_encode($events));

        if ($found) {
            $this->SetValue('Updated', time());
        } elseif (!$live) {
            $this->SetStatus(self::STATUS_NO_DEVICE);
        }
        return $found;
    }

    private function Ding(array $svc): void
    {
        $name = $svc['accessoryInformation']['Name'] ?? ($svc['serviceName'] ?? 'Ring');
        $this->SendDebug('Ding', $name . ' (' . ($svc['type'] ?? '') . ')', 0);
        $this->SetValue('Ding', true);
        $this->SetValue('LastDing', time());
        $this->SetValue('LastStatus', $this->Now() . ' – Es hat geklingelt (' . $name . ')');
        $this->SetTimerInterval('DingReset', max(1, $this->ReadPropertyInteger('DingSeconds')) * 1000);
    }

    private function FilterServices(array $services): array
    {
        $man = trim($this->ReadPropertyString('Manufacturer'));
        $filter = trim($this->ReadPropertyString('NameFilter'));
        $out = [];
        foreach ($services as $svc) {
            if (!is_array($svc)) {
                continue;
            }
            $info = $svc['accessoryInformation'] ?? [];
            if ($man !== '' && stripos((string) ($info['Manufacturer'] ?? ''), $man) === false) {
                continue;
            }
            $name = ($info['Name'] ?? '') . ' ' . ($svc['serviceName'] ?? '');
            if ($filter !== '' && stripos($name, $filter) === false) {
                continue;
            }
            $out[] = $svc;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Verbindung / Login
    // ------------------------------------------------------------------

    private function Connect(bool $relogin): void
    {
        if ($relogin || $this->ReadAttributeString('Token') === '' || $this->ReadAttributeInteger('TokenExpiry') < time() + 60) {
            if (!$this->Login()) {
                $this->ConfigureParent(false);
                return;
            }
        }
        $this->SetBuffer('LastPacket', (string) time());
        $this->ConfigureParent(true, true);
        $this->Update();
    }

    private function Login(): bool
    {
        $code = 0;
        $res = $this->Http('POST', '/api/auth/login', [
            'username' => $this->ReadPropertyString('Username'),
            'password' => $this->ReadPropertyString('Password'),
        ], '', $code);

        if ($code === 0) {
            $this->SetStatus(self::STATUS_NOT_REACHABLE);
            return false;
        }
        if ($code < 200 || $code >= 300 || empty($res['access_token'])) {
            $this->SendDebug('Login', 'fehlgeschlagen (HTTP ' . $code . '): ' . json_encode($res), 0);
            $this->LogMessage('Homebridge-Login fehlgeschlagen (HTTP ' . $code . ')', KL_WARNING);
            $this->SetStatus(self::STATUS_LOGIN_FAILED);
            return false;
        }

        $this->WriteAttributeString('Token', (string) $res['access_token']);
        $this->WriteAttributeInteger('TokenExpiry', time() + (int) ($res['expires_in'] ?? 3600));
        $this->SendDebug('Login', 'OK, gültig ' . (int) ($res['expires_in'] ?? 0) . ' s', 0);
        return true;
    }

    private function ConfigureParent(bool $active, bool $forceReconnect = false): void
    {
        $parent = $this->GetParentId();
        if ($parent === 0) {
            return;
        }

        $url = '';
        $host = rtrim(trim($this->ReadPropertyString('Host')), '/');
        if ($host !== '') {
            $ws = preg_replace('#^http#i', 'ws', $host);
            $url = $ws . '/socket.io/?EIO=4&transport=websocket&token=' . rawurlencode($this->ReadAttributeString('Token'));
        }

        $changed = false;
        if (IPS_GetProperty($parent, 'URL') !== $url) {
            IPS_SetProperty($parent, 'URL', $url);
            $changed = true;
        }
        if (IPS_GetProperty($parent, 'Active') !== $active) {
            IPS_SetProperty($parent, 'Active', $active);
            $changed = true;
        }
        if ($changed) {
            IPS_ApplyChanges($parent);
        } elseif ($active && $forceReconnect) {
            IPS_SetProperty($parent, 'Active', false);
            IPS_ApplyChanges($parent);
            IPS_SetProperty($parent, 'Active', true);
            IPS_ApplyChanges($parent);
        }
    }

    /**
     * Legt den WS-Client an und verbindet ihn, falls noch kein Parent vorhanden ist.
     */
    private function EnsureParent(): void
    {
        if ($this->GetParentId() > 0) {
            return;
        }
        $ws = IPS_CreateInstance(self::WS_CLIENT_GUID);
        IPS_SetName($ws, IPS_GetName($this->InstanceID) . ' (WebSocket)');
        IPS_SetProperty($ws, 'Active', false);
        IPS_ApplyChanges($ws);
        IPS_ConnectInstance($this->InstanceID, $ws);
    }

    private function GetParentId(): int
    {
        return (int) (IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    /**
     * REST-Aufruf mit Token und automatischem Re-Login bei 401.
     */
    private function Api(string $method, string $path, ?array $body, ?int &$code = null)
    {
        $code = 0;
        if ($this->ReadAttributeString('Token') === '' || $this->ReadAttributeInteger('TokenExpiry') < time() + 60) {
            if (!$this->Login()) {
                return null;
            }
        }
        $res = $this->Http($method, $path, $body, $this->ReadAttributeString('Token'), $code);
        if ($code === 401 && $this->Login()) {
            $res = $this->Http($method, $path, $body, $this->ReadAttributeString('Token'), $code);
        }
        return $res;
    }

    private function Http(string $method, string $path, ?array $body, string $token, ?int &$code = null)
    {
        $url = rtrim(trim($this->ReadPropertyString('Host')), '/') . $path;
        $headers = ['Accept: application/json'];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $ch = curl_init($url);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => self::HTTP_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $this->SendDebug('HTTP', $method . ' ' . $path . ' -> ' . $code . ($err !== '' ? ' ' . $err : ''), 0);
        if ($raw === false || $raw === '') {
            return null;
        }
        $json = json_decode($raw, true);
        return is_array($json) ? $json : ['message' => substr((string) $raw, 0, 300)];
    }

    // ------------------------------------------------------------------
    // Variablen & Profile
    // ------------------------------------------------------------------

    private function MaintainVariables(): void
    {
        $this->RegisterVariableBoolean('Ding', $this->Translate('Klingelt'), 'HBR.Ding', 0);
        $this->RegisterVariableInteger('LastDing', $this->Translate('Letztes Klingeln'), '~UnixTimestamp', 1);
        $this->RegisterVariableBoolean('Open', $this->Translate('Tür öffnen'), 'HBR.Open', 2);
        $this->EnableAction('Open');
        $this->RegisterVariableInteger('LockState', $this->Translate('Schlossstatus'), 'HBR.LockState', 3);
        $this->RegisterVariableInteger('Battery', $this->Translate('Akkustand'), '~Battery.100', 4);
        $this->RegisterVariableBoolean('LowBattery', $this->Translate('Akku schwach'), '~Battery', 5);
        $this->RegisterVariableBoolean('Charging', $this->Translate('Lädt'), 'HBR.Charging', 6);
        $this->RegisterVariableString('LastStatus', $this->Translate('Letzter Status'), '', 7);
        $this->RegisterVariableInteger('Updated', $this->Translate('Letzte Aktualisierung'), '~UnixTimestamp', 8);
    }

    private function CreateProfiles(): void
    {
        $this->EnsureProfile('HBR.Ding', VARIABLETYPE_BOOLEAN, 'Bell', [
            [0, $this->Translate('ruhig'), '', -1],
            [1, $this->Translate('klingelt'), '', 0xFF9900],
        ]);
        $this->EnsureProfile('HBR.Open', VARIABLETYPE_BOOLEAN, 'Door', [
            [0, $this->Translate('Öffnen'), '', -1],
            [1, $this->Translate('wird geöffnet'), '', 0x00CC00],
        ]);
        $this->EnsureProfile('HBR.Charging', VARIABLETYPE_BOOLEAN, 'Battery', [
            [0, $this->Translate('nein'), '', -1],
            [1, $this->Translate('ja'), '', 0x00CC00],
        ]);
        $this->EnsureProfile('HBR.LockState', VARIABLETYPE_INTEGER, 'Lock', [
            [0, $this->Translate('offen'), 'LockOpen', 0x00CC00],
            [1, $this->Translate('verriegelt'), 'LockClosed', -1],
            [2, $this->Translate('blockiert'), 'Warning', 0xFF3300],
            [3, $this->Translate('unbekannt'), '', -1],
        ]);
    }

    private function EnsureProfile(string $name, int $type, string $icon, array $associations): void
    {
        if (IPS_VariableProfileExists($name) && IPS_GetVariableProfile($name)['ProfileType'] !== $type) {
            IPS_DeleteVariableProfile($name);
        }
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        if ($type === VARIABLETYPE_INTEGER) {
            IPS_SetVariableProfileValues($name, 0, 3, 1);
        }
        foreach ($associations as [$value, $text, $aIcon, $color]) {
            IPS_SetVariableProfileAssociation($name, $value, $text, $aIcon, $color);
        }
    }

    private function Now(): string
    {
        return date('d.m.Y H:i:s');
    }
}
