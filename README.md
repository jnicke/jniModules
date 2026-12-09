# jniModules

Eigene IP-Symcon-Module von jnicke.

| Modul | Beschreibung |
|---|---|
| [jniFeiertage](#jnifeiertage) | Zeigt an, ob heute ein Feiertag ist |
| [jniEnergyForecast](#jnienergyforecast) | Verbrauchsprognose mit Kostenrechnung und Diagrammen |
| [jniDWDWetter](#jnidwdwetter) | Wettervorhersage, Textberichte und Wettersymbole direkt vom Deutschen Wetterdienst |
| [jniVVOAbfahrt](#jnivvoabfahrt) | Abfahrtsmonitor für DVB/VVO-Haltestellen mit Echtzeit |
| [jniPegelstand](#jnipegelstand) | Wasserstand, Abfluss, Tendenz und Alarmstufe einer PEGELONLINE-Messstation |
| [jniHomebridgeRing](#jnihomebridgering) | Ring-Gerät aus Homebridge: Klingeln live, Akkustand, Tür öffnen |

---

## jniFeiertage
abgekupfert von Dave zum 1. test für mich
Dieses Modul zeigt an, ob es sich heute um einen Feiertag handelt.
Im Konfigurationsformular muss das Bundesland ausgewählt werden.

**Befehlsreferenz:**

**IQLFT_Update** dient zum Aktualisieren der Instanz
```php
<?php
IQLFT_Update( interger $InstanceID );
?>
```
**ChangeLog**

06.11.2015

-Neu: Feiertage für Osterreich hinzugefügt

---

## jniEnergyForecast

Verbrauchsprognose und Kostenrechnung für einen archivierten Zähler (Strom, Gas, Wasser …)
mit Diagrammen für IPSView und WebFront.

### Herkunft / Dank

Die Idee und der Funktionsumfang gehen auf das Projekt **RS Energy Forecast** von
**Raketenschnecke** zurück (<https://www.raketenschnecke.net/rs-projekte/rs-ips-energy-forecast/>),
das hier seit 2016 lief: Tagesprognose, Forecast für die Abrechnungsperiode, Kostenmanager
mit Abschlagsvergleich und HighCharts-Diagramme. Vielen Dank an Raketenschnecke für die Vorlage!

jniEnergyForecast ist eine **eigenständige Neuimplementierung** als Symcon-Modul – es enthält
keinen Code aus dem Original. Übernommen sind Idee und Konzept, Berechnung und Darstellung
sind neu (u. a. saisonale Prognose aus dem Vorjahresverlauf, IPSView-taugliche Variablen,
Chart.js statt HighCharts).

### Voraussetzungen

- Zählervariable (z. B. Gesamtverbrauch in kWh oder m³), die im Archiv mit Aggregationstyp **Zähler** geloggt wird
- mindestens 14 Tage Daten; für die saisonale Prognose idealerweise ein volles Vorjahr
- optional: archivierte Außentemperatur für die witterungsbereinigte Prognose (Heizung/Gas)

### Prognose-Logik

| Zeitraum | Berechnung |
|---|---|
| Heute | Ist bis jetzt + Stundenprofil des gleichen Wochentags (letzte n Wochen) für den Rest des Tages |
| Folgetage | 7-Tage-Mittel um den gleichen Kalendertag 1–3 Jahre zurück × Niveaufaktor (letzte 28 Tage ggü. Vergleichsjahr, begrenzt 0,75–1,25) × Wochentagsfaktor |
| ohne Historie | Wochentags-Median der letzten n Wochen |
| Plan | vertraglicher Jahresverbrauch, saisonal verteilt nach dem Verlauf der Vorperiode |

### Witterungsbereinigte Prognose (Heizgradtage)

Sobald unter *Witterung / Heizgradtage* eine archivierte Außentemperatur gewählt ist:

- **Heizgradtage** je Tag: HGT = max(0, Heizgrenze − Tagesmittel der Außentemperatur), Heizgrenze Standard 15 °C
- **Modell**: Tagesverbrauch = Grundlast + Faktor × HGT, lineare Regression über die letzten 365 Tage
  (Heiztage mit HGT ≥ 1 und Verbrauch > 0, Ausreißer > 2,5 σ werden einmal entfernt, mind. 20 Heiztage)
- optional **getrennt nach Werktag und Wochenende/Feiertag** (gesetzliche Feiertage des gewählten Bundeslands)
- Tage ohne Heizbedarf (HGT = 0): Median der Sommertage der letzten 365 Tage (Warmwasser bzw. Heizung aus)
- **Temperatur der Zukunft**: die nächsten 7 Tage aus [Open-Meteo](https://open-meteo.com/) (Koordinaten aus der
  Symcon-Standort-Instanz oder der Konfiguration, Abruf höchstens stündlich), danach Mittel der HGT um den gleichen
  Kalendertag der Vorjahre (±3 Tage, bis 3 Jahre zurück)
- Heute: Tagessumme aus dem Modell, verteilt nach dem Stundenprofil
- *Temperatur gültig ab*: ältere Temperaturwerte werden ignoriert (z. B. wenn der Sensor anfangs nicht draußen hing)
- ohne ausreichendes Modell wird automatisch die Standard-Prognose verwendet

Kennzahlen:

- **Witterungsbereinigt ggü. Vorjahr**: Periode bis gestern ggü. gleichem Zeitraum im Vorjahr; der Heizanteil des
  Vorjahres (Verbrauch − Grundlast) wird mit dem Verhältnis der Heizgradtage auf das Wetter dieses Jahres umgerechnet.
  Gezählt werden nur Tage mit Verbrauch und Temperatur in beiden Jahren.
  Ein negativer Achsenabschnitt im Modell ist normal, wenn die Heizung an milden Tagen ganz aus bleibt (effektive Heizgrenze liegt dann unter der eingestellten).
- **Verbrauch je Heizgradtag**: Modell-Faktor (365 Tage) und Ist der letzten 30 Tage (ohne Grundlast), bei Gas in kWh/Kd
- **Modellgüte R²**, Heizgradtage gestern / Periode bisher / Vorjahr

### Gas

Zählerart *Gas (m³ → kWh)*:

- kWh = m³ × **Brennwert** × **Zustandszahl** (beide von der Gasrechnung)
- Arbeitspreis in ct/kWh und vertraglicher Jahresverbrauch in kWh – wie auf der Rechnung
- Hauptvariablen in m³, zusätzlich *Heute/Monat/Periode/Folgeperiode … (kWh)*; Diagramme zeigen kWh im Tooltip
- statt „Grundlast in W“ gibt es **Grundlast je Tag** (Median der Tage ohne Heizbedarf = Warmwasser/Sommer; ohne Witterung Ø der 3 niedrigsten Tage der letzten 28 Tage)

### Variablen

Alle Werte sind einfache Float-Variablen mit klassischen Variablenprofilen
(`EFC.Energy.<Einheit>`, `EFC.Euro`, `EFC.Percent`, `EFC.Deviation`, `EFC.Watt`, `EFC.HDD`, `EFC.PerHDD.<Einheit>`, `EFC.R2`)
und damit direkt in IPSView nutzbar:

- Heute Ist / Prognose / Prognose in % vom Ø
- Woche Ist, Monat Ist / Prognose, Periode Ist / Prognose / Abweichung zum Plan
- Periode Kosten, Abschläge + Buchungen, Saldo (+ Guthaben / − Nachzahlung)
- Folgeperiode Verbrauch, Kosten, empfohlener Abschlag
- Grundlast (Strom: Ø der niedrigsten Stunde der letzten 7 Tage in W; Gas: je Tag)
- Gas: kWh-Varianten der wichtigsten Werte
- Witterung: Heizgradtage gestern / Periode / Vorjahr, witterungsbereinigt ggü. Vorjahr, je Heizgradtag (Modell / 30 Tage), R²
- optional 12 Monatsvariablen (Ist + Prognose), benennen sich mit der Periode selbst um

Optional werden *Heute Prognose*, *Periode Ist*, *Periode Prognose*, *Periode Saldo*, *Grundlast* sowie
*Heizgradtage gestern*, *witterungsbereinigt* und *je Heizgradtag* archiviert (Verlaufsdiagramme).

### Zählerwechsel

Frühere Zähler werden mit Ausbautag und eigenem Faktor eingetragen. Bis einschließlich Ausbautag zählt der alte
Zähler, ab Ausbautag der Nachfolger. Optional wird die Lücke zwischen letztem Wert des alten und erstem Wert des
neuen Zählers geschätzt und gleichmäßig verteilt.

### Diagramme

Das Modul stellt die Diagramme über einen WebHook bereit (z. B. für das Web-Control in IPSView):

```
http://<Symcon-IP>:3777/hook/efc<InstanzID>                 Dashboard (Kennzahlen + Diagramme)
http://<Symcon-IP>:3777/hook/efc<InstanzID>?chart=stats     Tabelle Betrachtungszeitraum: Heute/Woche/Monat/Periode – Ist, Prognose, Plan, Vergleich
                                                ?chart=costs     Tabelle Vertragskosten: je Monat Verbrauch, Kosten, Abschlag, Saldo; Folgeperiode
http://<Symcon-IP>:3777/hook/efc<InstanzID>?chart=today     Heute: Stundenwerte, Ø Wochentag, gestern, Außentemperatur
                                                ?chart=week      Woche: Ist/Prognose, Spanne + Ø der letzten n Wochen, Ø Temperatur
                                                ?chart=months    Monate: Ist/Prognose, Vorjahr, Plan, Heizgradtage, Kosten im Tooltip
                                                ?chart=period    Periode kumuliert inkl. Δ zur Vorperiode
                                                ?chart=model     Heizgradtag-Modell: Tagesverbrauch über HGT mit Regressionsgeraden
```

Optionen: `&theme=dark|light`, `&bg=<hex>|transparent`, `&refresh=<Sekunden>` (Standard 300), `&header=0`

Die Diagramme nutzen [Chart.js](https://www.chartjs.org/) (MIT-Lizenz), lokal unter `jniEnergyForecast/libs/` abgelegt – es wird kein Internet benötigt.

### Befehlsreferenz

```php
EFC_Update(int $InstanceID);            // alle Werte sofort neu berechnen
EFC_GetModelInfo(int $InstanceID);      // Heizgradtag-Modell als Text (auch Button im Formular)
```

### ChangeLog

17.11.2026
- Neu: jniEnergyForecast als Nachfolger von RS Energy Forecast (Raketenschnecke)
- Zählerwechsel (alter/neuer Zähler mit Faktor und Lückenschätzung)
- Gas: Umrechnung m³ → kWh (Brennwert × Zustandszahl), Preise in kWh, Grundlast je Tag
- Witterungsbereinigte Prognose mit Heizgradtagen (Regression, optional Werktag/Wochenende+Feiertag, Open-Meteo)
- Kennzahlen: witterungsbereinigt ggü. Vorjahr, Verbrauch je Heizgradtag, R²
- Diagramme: Außentemperatur, Heizgradtage, neues Modell-Diagramm
- Tabellen „Betrachtungszeitraum“ und „Vertragskosten“ (wie im RS-Original, neu gestaltet), Planverteilung über ±3 Tage geglättet

---

## jniDWDWetter

Wettervorhersage direkt aus den offenen Daten des [Deutschen Wetterdienstes](https://opendata.dwd.de) –
ohne Home Assistant, ohne FTP-Zugang, ohne API-Schlüssel.

### Datenquellen

- **MOSMIX_L** (DWD): stündliche Vorhersagewerte für 10 Tage für eine MOSMIX-Station
- **Textberichte** (DWD): Wetterbericht Heute, Morgen, Übermorgen und Tag 4 je Bundesland
- **UV-Index** (optional) über [Open-Meteo](https://open-meteo.com), da MOSMIX keinen UV-Wert enthält

Der DWD wird höchstens alle *n* Minuten abgerufen (Standard 30), die aktuellen Werte werden in kürzerem
Abstand (Standard 5 Minuten) aus den Stundenwerten neu berechnet.

### Konfiguration

- **MOSMIX-Station** (Kennung, z. B. `10488` = Dresden-Flughafen, `O458` = Dresden-Hosterwitz) –
  [Stationskatalog des DWD](https://www.dwd.de/DE/leistungen/met_verfahren_mosmix/mosmix_stationskatalog.cfg)
- **Breiten-/Längengrad** – nur für den UV-Index
- **Anzahl Vorhersagetage** (1–10), **Aktualisierung** der aktuellen Werte, **DWD höchstens abrufen alle** … Minuten
- **Niederschlag/Gewitter/Nebel als Tageszustand ab** … Stunden
- **Textvorhersage**: an/aus und **Region** (Bundesland); optional Zeichen am Textende anhängen und die Berichte
  zusätzlich als Dateien schreiben (ISO-8859-1, für alte Wetterbericht-Seiten)
- **Darstellung**: Variable „Ist es Tag“ für das Tag-/Nachtsymbol von heute, Wettersymbole als Medienobjekte an/aus,
  **Symbolsatz** Meteocons (im Modul enthalten) oder eigener Ordner mit VClouds-Nummerierung (0.png–47.png,
  fehlende Bilder → Meteocons)
- Knopf **Jetzt aktualisieren**

### Variablen

**Aktuell**

| Ident | Name | Profil |
|---|---|---|
| Temperatur | Temperatur | ~Temperature |
| Bewoelkungsgrad | Bewölkungsgrad | DWDW.Prozent |
| Druck | Luftdruck | DWDW.Luftdruck |
| Nebelwahrscheinlichkeit | Nebelwahrscheinlichkeit | DWDW.Prozent |
| Niederschlag | Niederschlag | DWDW.Niederschlag |
| Sichtweite | Sichtweite | DWDW.Sichtweite |
| Sonnenscheindauer | Sonnenschein (laufende Stunde) | DWDW.Sonnenschein |
| Wind / Windboeen | Wind / Windböen | DWDW.Wind |
| Windrichtung | Windrichtung | DWDW.Windrichtung (16-teilige Windrose, Interpolation über 360°/0°) |
| UVIndex | UV-Index (Tagesmaximum) | ~UVIndex, nur mit Open-Meteo |
| Datenstand | Datenstand MOSMIX | ~UnixTimestamp |

**Je Vorhersagetag** (`Tag0_` = heute … `Tag9_`): Datum, Wochentag, Temperatur Max/Min, Wetterzustand
(Home-Assistant-kompatibler Code, z. B. `sunny`, `rainy`), Wetterzustand Text, Niederschlag,
Regenwahrscheinlichkeit, Sonnenstunden und Wettersymbol (Medienobjekt).

**Textvorhersage**: Heute, Morgen, Übermorgen, Tag 4 und Stand.

Alles klassische Variablenprofile und damit direkt in IPSView nutzbar.

### Kachel

Für die Symcon-Visualisierung gibt es eine eigene Kachel: aktuelle Temperatur und Zustand, Wind mit Richtungspfeil,
Regen, Wolken und UV, eine Liste der Vorhersagetage mit Regenwahrscheinlichkeit und Temperaturbalken; bei großer
Kachel bzw. im Vollbild zusätzlich der DWD-Text für heute und morgen.

### Wettersymbole

Mitgeliefert werden die [Meteocons](https://github.com/basmilius/weather-icons) von Bas Milius
(MIT-Lizenz, siehe `jniDWDWetter/symbole/LICENSE.txt`). Jedes Symbol ist ein eigenes Medienobjekt der Instanz.

### Befehlsreferenz

```php
DWDW_Update(int $InstanceID);   // Vorhersage, Texte und UV-Index sofort abrufen
```

### ChangeLog

18.11.2026
- Neu: jniDWDWetter (MOSMIX_L, DWD-Textberichte, UV-Index über Open-Meteo, Kachel)
- Meteocons als mitgelieferter Symbolsatz, eigener Symbol-Ordner weiterhin möglich, eigenes Symbol für starken Regen
- Windrichtung aus MOSMIX mit 16-teiliger Windrose

---

## jniVVOAbfahrt

Abfahrtsmonitor für eine Haltestelle der DVB (Dresden) bzw. des VVO, mit Echtzeitdaten aus der
VVO-WebAPI (`webapi.vvo-online.de`, kein API-Schlüssel nötig). Idee nach
[dvb-browser](https://github.com/pabra/dvb-browser) von pabra und [dvbjs](https://github.com/kiliankoe/dvbjs) von kiliankoe.

### Konfiguration

- **Haltestelle**: unten im Formular suchen, Treffer erscheinen in der Auswahlliste (z. B. Berthold-Haupt-Straße = 33000094)
- **Filter**: Verkehrsmittel, Linien, Richtungen (Textteil), Steige/Gleise
- **Fußweg**: fest oder **je Steig** aus der Entfernung Standort → Steig (Grundzeit bis vor die Tür + Luftlinie × Umwegfaktor / Gehtempo,
  Standard 60 s, 1,3, 4,5 km/h); einzelne Steige lassen sich in der Tabelle *Fußweg je Steig* manuell festlegen.
  Abfahrten, die man nicht mehr schafft, werden ausgegraut oder ausgeblendet; daraus *Losgehen in* und *Jetzt losgehen*.
  Die berechneten Zeiten stehen unten im Formular und an den Steigen auf der Karte.
- **Störungen**: Baustellen/Umleitungen der Linien dieser Haltestelle (alle 15 min)
- **Aktualisierung**: Intervall (Standard 60 s), optional nur in einem Zeitfenster und nur Mo–Fr

### Variablen

Nächste Linie, Nächstes Ziel, Nächste Abfahrt (Uhrzeit), Abfahrt in (min), Verspätung, Steig,
Losgehen in (min), Jetzt losgehen, Ausfall in der Liste, Störungen / Baustellen, Datenstand.
Die *nächste* Abfahrt ist immer die nächste **erreichbare** (Fußweg berücksichtigt) und nicht ausfallende.

### Kachel

HTML-SDK-Kachel im DVB-Stil: Linie, Ziel, Steig, Verspätung, Auslastung, Ausfälle (durchgestrichen mit Grund),
Countdown läuft im Browser weiter. Ein Klick auf die Störungszeile zeigt die Meldungen im Detail.

### Karte

Kleine Karte mit den Steigen der Haltestelle (rechts neben der Liste, bei schmaler Ansicht darunter):

- Lage der Steige aus der EFA des VVO (`efa.vvo-online.de`, täglich erneuert, Button *Steige neu laden*)
- Steig der **nächsten Abfahrt blinkt** (wahlweise der nächsten *erreichbaren* mit Fußweg), schneller sobald *Jetzt losgehen* gilt
  bzw. die Abfahrt kaum noch zu schaffen ist; darunter Linie, Ziel, Steig und Minuten
- Farbe der Steige nach Verkehrsmittel (Straßenbahn rot, Bus blau …)
- optional der eigene Standort mit Beschriftung (wenn näher als 600 m): eigene Koordinaten oder, wenn leer, die Symcon-Standort-Instanz
- Kartenbild: OpenStreetMap-Kacheln über den WebHook (`?tile=z/x/y`), 30 Tage in `<Symcon>/jniVVOAbfahrt/kacheln/` zwischengespeichert,
  nur für die Umgebung der Haltestelle; im dunklen Theme automatisch invertiert. Kartendaten © OpenStreetMap-Mitwirkende.

### IPSView / Browser (WebHook)

Dieselbe Ansicht als eigenständige Seite, z. B. für ein **Web-Control in IPSView**:

```
http://<Symcon-IP>:3777/hook/vvo<InstanzID>
```

Optionen: `?theme=dark|light`, `&bg=<hex>|transparent`, `&size=<Schriftgröße px>` (Standard 15),
`&header=0` (ohne Haltestellenkopf), `&refresh=<s>` (Datenabruf der Seite, Standard 20), `&icons=0`,
`&view=beide|liste|karte` (z. B. Liste und Karte in zwei getrennten Web-Controls).
Die Seite lädt nur die Daten neu (`?json=1`), ohne Flackern; der Minuten-Countdown läuft lokal weiter.
Icons werden als SVG direkt eingebettet (die Symcon-icons.js läuft außerhalb der Visualisierung nicht).

### Befehlsreferenz

```php
VVO_Update(int $InstanceID);                       // sofort abrufen
VVO_Suchen(int $InstanceID, string $Suchbegriff);  // Haltestellen suchen, liefert JSON [{id, name, ort}]
VVO_GetAbfahrten(int $InstanceID);                 // aktuelle Abfahrten als JSON
VVO_LadeSteige(int $InstanceID);                   // Lage der Steige für die Karte neu laden
```

`VVO_GetAbfahrten` liefert je Abfahrt: `l` Linie, `z` Ziel, `m` Verkehrsmittel, `s` Steig, `p` Plan- und `e` Echtzeit (Unix),
`v` Verspätung in min (`null` = keine Echtzeit), `a` Ausfall, `ag` Ausfallgrund, `o` Auslastung, `st` Status, `f` Fußweg zum Steig in s.

### ChangeLog

19.11.2026
- Neu: jniVVOAbfahrt
- Countdown bis zum nächsten Abruf, größere Schrift in der WebHook-Ansicht
- Karte mit den Steigen, blinkender Steig der nächsten Abfahrt, eigener Standort
- Fußweg je Steig aus der Entfernung zum Standort (mit manueller Korrektur je Steig)

---

## jniPegelstand

Wasserstand einer Messstation von [PEGELONLINE](https://www.pegelonline.wsv.de/) (Wasserstraßen- und
Schifffahrtsverwaltung des Bundes), z. B. Elbe / Pegel Dresden.

### Herkunft / Lizenz

Überarbeitete Fassung von [SymconPegelstand](https://github.com/nik78476/SymconPegelstand) von
**Mike Fröhlich (nik78476)**, zuvor als Fork [jniSymconPegelstand](https://github.com/jnicke/jniSymconPegelstand).
Das Original steht unter [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/); diese Lizenz gilt
auch für jniPegelstand.

### Umstieg vom Original-Modul

Modul-GUID `{1BB853CC-67CE-41BC-801F-33359361D6CB}` und Prefix `PGL` sind gleich geblieben. Dadurch arbeiten
bestehende Instanzen weiter, die Variablen `Pegelaktuell` und `Tendenz` behalten Objekt-ID und Archiv.

**Wichtig:** Vorher die Store-Version (SymconPegelstand von nik78476) bzw. den Fork entfernen – zwei Module mit
derselben GUID kann Symcon nicht gleichzeitig laden.

### Konfiguration

- **Mess-Station**: Auswahl aus der Stationsliste von PEGELONLINE (*Gewässer – Station (km)*), täglich neu geladen,
  sofort über *Stationsliste neu laden*
- **Aktualisierungsintervall** in Minuten (Standard 15, PEGELONLINE liefert meist 15-Minuten-Werte)
- **Tendenz**: Zeitraum (Standard 3 h) und Schwelle (Standard 2 cm); die Tendenz wird per Regressionsgerade aus allen
  Messwerten des Zeitraums berechnet
- **Alarmstufen 1–4** in cm (0 = nicht genutzt), für die Elbe in Dresden laut Landeshochwasserzentrum Sachsen
  400 / 500 / 600 / 700 cm (vor Nutzung prüfen)

### Variablen

| Ident | Name | Profil |
|---|---|---|
| Pegelaktuell | Pegelstand aktuell | PGL.Pegelstand (cm) |
| Tendenz | Tendenz | PGL.Tendenz (−1 fallend, 0 gleichbleibend, 1 steigend) |
| Aenderung | Änderung | PGL.Rate (cm/h), Steigung der Regressionsgeraden im Tendenz-Zeitraum |
| Aenderung1h | Änderung 1 Stunde | PGL.Differenz (cm), aktueller Wert − Wert vor 1 Stunde |
| Aenderung24h | Änderung 24 Stunden | PGL.Differenz (cm), aktueller Wert − Wert vor 24 Stunden |
| Abfluss | Abfluss | PGL.Abfluss (m³/s), nur wenn die Station Abfluss liefert |
| Messzeitpunkt | Messzeitpunkt | ~UnixTimestamp |
| StatusMnwMhw | Status (MNW/MHW) | PGL.Status (0 unbekannt, 1 niedrig, 2 normal, 3 hoch) |
| StatusNswHsw | Status Schifffahrt (NSW/HSW) | PGL.Status |
| Alarmstufe | Alarmstufe | PGL.Alarmstufe (0–4), nur wenn Richtwerte gesetzt |

Alles klassische Variablenprofile und damit direkt in IPSView nutzbar.

### Befehlsreferenz

```php
PGL_Update(int $InstanceID);           // Werte sofort abrufen
PGL_ReloadStations(int $InstanceID);   // Stationsliste neu von PEGELONLINE laden
```

Debug-Ausgaben (URLs, Antworten) im Debug-Fenster der Instanz.

### ChangeLog

20.11.2026
- Neu in jniModules: jniPegelstand (aus SymconPegelstand 1.6 / jniSymconPegelstand 1.7)
- Tendenz per Regression über einstellbaren Zeitraum statt Vergleich mit dem Vorabruf, dazu Änderung in cm/h
- Abfluss, Messzeitpunkt, Status MNW/MHW und NSW/HSW, Alarmstufen
- Stationsliste dynamisch statt fest im Formular, Intervall in Minuten, HTTP-Timeout, Instanzstatus
- Profile korrigiert, kein Abruf vor dem Kernel-Start
- Änderung über 1 Stunde und 24 Stunden (Wert, der zum jeweiligen Zeitpunkt gültig war)

---

## jniHomebridgeRing

Bindet ein Ring-Gerät (z. B. Ring Intercom) über [homebridge-ring](https://github.com/dgreif/ring) und die
Homebridge-Oberfläche (Config UI X) in Symcon ein – ohne eigene Anmeldung an der Ring-Cloud.

### Warum über Homebridge?

Ring blockiert seit November 2026 viele inoffizielle Clients (HTTP 406 beim Login); die Ring-Integration von
Home Assistant war davon betroffen, homebridge-ring lief weiter. Das Modul nutzt deshalb die bestehende,
funktionierende Homebridge-Verbindung, statt selbst mit der Ring-API zu sprechen.

### Funktionsweise

- **Live-Verbindung** zur Homebridge-Oberfläche per WebSocket (socket.io, Namespace `/accessories`) über einen
  Symcon-**WS-Client**, den das Modul selbst anlegt und konfiguriert (URL mit Token)
- Klingeln (`Doorbell` / `StatelessProgrammableSwitch`), Akkustand und Schlossstatus kommen in Echtzeit;
  Doorbell und Stateless Switch melden dasselbe Klingeln und werden zu einem Ereignis zusammengefasst
- **Tür öffnen** über die REST-API (`PUT /api/accessories/{uniqueId}`, `LockTargetState = 0`)
- zusätzlich regelmäßige REST-Abfrage (`GET /api/accessories`) als Rückfallebene
- Anmeldung mit Benutzer/Passwort der Homebridge-Oberfläche; der Token wird vor Ablauf der 8-Stunden-Sitzung
  erneuert, nach 90 s ohne Daten (Ping alle 25 s) wird die Verbindung neu aufgebaut

### Voraussetzungen

- Homebridge mit homebridge-ring und Homebridge-Oberfläche (Config UI X), getestet mit Homebridge 2.5.1 / Config UI X 5.30.2
- zum Öffnen: **Zubehörsteuerung** (früher „Insecure Mode“, `homebridge -I`) in den Homebridge-Einstellungen aktiv –
  erkennbar am Reiter *Accessories* in der Oberfläche
- am besten ein eigener Benutzer für Symcon in der Homebridge-Oberfläche

### Konfiguration

- **Adresse der Homebridge-Oberfläche**, z. B. `http://192.168.1.168:8581`
- **Benutzer / Passwort**
- **Hersteller-Filter** (Standard `Ring`) und optional **Namensfilter** (Teil des Gerätenamens), falls mehrere Ring-Geräte vorhanden sind
- **„Klingelt“ aktiv für** n Sekunden (Standard 10), **„Tür öffnen“ zurücksetzen** nach n Sekunden (Standard 3),
  **REST-Abfrage** alle n Minuten (Standard 15)

### Variablen

| Ident | Name | Profil |
|---|---|---|
| Ding | Klingelt | HBR.Ding (ruhig / klingelt), geht nach der eingestellten Zeit wieder aus |
| LastDing | Letztes Klingeln | ~UnixTimestamp |
| Open | Tür öffnen | HBR.Open, schaltbar (z. B. in IPSView), setzt sich selbst zurück |
| LockState | Schlossstatus | HBR.LockState (0 offen, 1 verriegelt, 2 blockiert, 3 unbekannt) |
| Battery | Akkustand | ~Battery.100 |
| LowBattery | Akku schwach | ~Battery |
| Charging | Lädt | HBR.Charging, nur wenn das Gerät `ChargingState` liefert |
| LastStatus | Letzter Status | Text (letzte Aktion / Fehler) |
| Updated | Letzte Aktualisierung | ~UnixTimestamp |

Alles klassische Variablenprofile und damit direkt in IPSView nutzbar.

### Befehlsreferenz

```php
HBR_OpenDoor(int $InstanceID);      // Tür öffnen, liefert true/false
HBR_Update(int $InstanceID);        // Werte sofort per REST abfragen
HBR_ListServices(int $InstanceID);  // gefundene Ring-Services mit Werten als Text (auch Button im Formular)
HBR_Reconnect(int $InstanceID);     // Live-Verbindung neu aufbauen
```

Debug-Ausgaben (socket.io-Pakete, HTTP-Aufrufe, Klingel-Ereignisse) im Debug-Fenster der Instanz.

### ChangeLog

07.12.2026
- Neu: jniHomebridgeRing (Klingeln live, Akkustand, Schlossstatus, Tür öffnen über Homebridge)
