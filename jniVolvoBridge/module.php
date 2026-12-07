<?php

declare(strict_types=1);

/**
 * jniVolvoBridge
 * Kind-Instanz der VolvoIO (demel42/IPSymconVolvo). Nutzt deren Anmeldung (Token/DPoP)
 * und stellt beliebige Endpunkte der Volvo Connected Vehicle API v2 für Skripte bereit.
 *
 *   JVB_Get($id, 'diagnostics')            -> array|false (dekodiertes JSON)
 *   JVB_Get($id, '')                       -> Fahrzeugdetails (Modell, Farbe, Bilder)
 *   JVB_Post($id, 'commands/honk', '{}')   -> array|false
 *   JVB_GetEnergy($id, 'state')            -> array|false (nur E-/PHEV)
 *   JVB_GetLocation($id, 'location')       -> array|false
 */
class jniVolvoBridge extends IPSModule
{
    private const DATA_TO_IO = '{83DF672B-CA66-5372-A632-E9A5406332A7}';

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('VIN', '');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $vin = trim($this->ReadPropertyString('VIN'));
        if ($vin === '') {
            $this->SetStatus(104);
            return;
        }
        $this->SetSummary($vin);
        $this->SetStatus(102);
    }

    /** Antworten der IO an die Kinder werden hier nicht benötigt. */
    public function ReceiveData($data)
    {
        return '';
    }

    public function Get(string $detail)
    {
        return $this->Call('GetApiConnectedVehicle', $detail, null);
    }

    public function Post(string $detail, string $postfields)
    {
        $pf = json_decode($postfields === '' ? '{}' : $postfields, true);
        if (!is_array($pf)) {
            $pf = [];
        }
        return $this->Call('PostApiConnectedVehicle', $detail, $pf);
    }

    public function GetEnergy(string $detail)
    {
        return $this->Call('GetApiEnergy', $detail, null);
    }

    public function GetLocation(string $detail)
    {
        return $this->Call('GetApiLocation', $detail, null);
    }

    /** Rohantwort als String (für Fehlersuche). */
    public function GetRaw(string $detail)
    {
        $r = $this->Send('GetApiConnectedVehicle', $detail, null);
        return $r === false ? 'false' : (string) $r;
    }

    private function Call(string $function, string $detail, $postfields)
    {
        $r = $this->Send($function, $detail, $postfields);
        if ($r === false || $r === '' || $r === null) {
            return false;
        }
        $j = json_decode((string) $r, true);
        return is_array($j) ? $j : false;
    }

    private function Send(string $function, string $detail, $postfields)
    {
        $vin = trim($this->ReadPropertyString('VIN'));
        if ($vin === '' || !$this->HasActiveParent()) {
            $this->SendDebug(__FUNCTION__, 'VIN fehlt oder VolvoIO nicht aktiv', 0);
            return false;
        }
        $data = [
            'DataID'   => self::DATA_TO_IO,
            'CallerID' => $this->InstanceID,
            'Function' => $function,
            'vin'      => $vin,
            'detail'   => $detail,
        ];
        if ($postfields !== null) {
            $data['postfields'] = $postfields;
        }
        $this->SendDebug(__FUNCTION__, $function . ' ' . $detail, 0);
        $ret = $this->SendDataToParent(json_encode($data));
        $this->SendDebug(__FUNCTION__, 'ret=' . (is_string($ret) ? $ret : var_export($ret, true)), 0);
        return $ret;
    }
}
