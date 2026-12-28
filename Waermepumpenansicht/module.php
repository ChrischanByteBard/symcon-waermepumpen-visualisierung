<?php

declare(strict_types=1);

/**
 * Wärmepumpenansicht: Kachel für IP-Symcon (HTML-SDK) mit den Ansichten Haus, Ring und Räume.
 *
 * Das Modul liest nur vorhandene Variablen und schaltet Sollwerte und Flüsterbetrieb über deren Aktion.
 * Es spricht nicht selbst mit Shelly, Faikout oder Onecta.
 */
class Waermepumpenansicht extends IPSModuleStrict
{
    private const ARCHIV = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

    private const KEINE_DATEN = 0;
    private const STANDBY = 1;
    private const HEIZEN = 2;
    private const KUEHLEN = 3;
    private const ABTAUEN = 4;
    private const STOERUNG = 5;
    private const LAEUFT = 6;

    private const STATUS = [
        self::KEINE_DATEN => ['key' => 'unbekannt', 'name' => 'Keine Daten', 'farbe' => 0x8593A1],
        self::STANDBY     => ['key' => 'standby', 'name' => 'Standby', 'farbe' => 0x8593A1],
        self::HEIZEN      => ['key' => 'heizen', 'name' => 'Heizt', 'farbe' => 0xE8762F],
        self::KUEHLEN     => ['key' => 'kuehlen', 'name' => 'Kühlt', 'farbe' => 0x2F86DC],
        self::ABTAUEN     => ['key' => 'abtauen', 'name' => 'Taut ab', 'farbe' => 0x2A9D94],
        self::STOERUNG    => ['key' => 'stoerung', 'name' => 'Störung', 'farbe' => 0xC8322B],
        self::LAEUFT      => ['key' => 'laeuft', 'name' => 'Läuft', 'farbe' => 0x2A9D94]
    ];

    private const RAUM_VARIABLEN = ['Ist', 'Soll', 'Ein', 'Modus', 'Tauscher'];

    /** Plätze im Haus, erster Buchstabe Etage, zweiter Seite */
    private const PLAETZE = ['ol' => 'oben links', 'or' => 'oben rechts', 'ul' => 'unten links', 'ur' => 'unten rechts'];

    /** Voreinstellung der Räume: Name, aktiv, Platz */
    private const RAEUME = [
        ['Wohnen', true, 'ol'],
        ['Küche', true, 'ul'],
        ['Schlafzimmer', true, 'ur'],
        ['Büro', false, 'or']
    ];

    private const ZEITRAEUME = ['tag', 'woche', 'monat', 'jahr'];
    private const ZAEHLER = ['Laufzeit', 'Starts', 'Abtauvorgaenge', 'StromKuehlen'];
    private const TAGE = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
    private const MONATE = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    private const ANLAGEN_VARIABLEN = [
        'VarAussen'     => 'Außentemperatur',
        'VarVerdichter' => 'Verdichter',
        'VarLeistung'   => 'Leistung',
        'VarErreichbar' => 'Erreichbar',
        'VarAbtauen'    => 'Abtauen',
        'VarStoerung'   => 'Störung',
        'VarFluester'   => 'Flüsterbetrieb',
        'VarStrom'      => 'Stromzähler',
        'VarWaerme'     => 'Wärmemengenzähler',
        'VarKaelte'     => 'Kältemengenzähler'
    ];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyBoolean('Testbetrieb', true);
        $this->RegisterPropertyBoolean('Ueberschrift', true);
        $this->RegisterPropertyString('Startansicht', 'haus');

        foreach (self::RAEUME as $i => [$name, $aktiv, $platz]) {
            $this->RegisterPropertyBoolean('Raum' . $i . 'Aktiv', $aktiv);
            $this->RegisterPropertyString('Raum' . $i . 'Name', $name);
            $this->RegisterPropertyString('Raum' . $i . 'Platz', $platz);
            foreach (self::RAUM_VARIABLEN as $feld) {
                $this->RegisterPropertyInteger('Raum' . $i . $feld, 0);
            }
        }
        foreach (array_keys(self::ANLAGEN_VARIABLEN) as $feld) {
            $this->RegisterPropertyInteger($feld, 0);
        }

        $this->RegisterPropertyString('WertHeizen', 'H');
        $this->RegisterPropertyString('WertKuehlen', 'C');
        $this->RegisterPropertyFloat('LeistungSchwelle', 100);
        $this->RegisterPropertyBoolean('AbtauenHerleiten', false);
        $this->RegisterPropertyFloat('AbtauenGrenze', 10);
        $this->RegisterPropertyInteger('MaxAlter', 0);
        $this->RegisterPropertyFloat('SollMin', 16);
        $this->RegisterPropertyFloat('SollMax', 30);

        // Nur für den Testbetrieb: gemerkte Bedienung, damit sich die Kachel wie echt verhält
        $this->RegisterAttributeString('TestSoll', '{}');
        $this->RegisterAttributeBoolean('TestFluester', false);

        // Zuletzt gelaufene Betriebsart, ihr wird auch der Stand-by-Strom zugeordnet
        $this->RegisterAttributeString('Betriebsart', 'heizen');

        $this->RegisterTimer('Aktualisieren', 0, 'WPA_Aktualisieren($_IPS[\'TARGET\']);');

        $this->SetVisualizationType(1);

        $optionen = [];
        foreach (self::STATUS as $wert => $s) {
            $optionen[] = ['Value' => $wert, 'Caption' => $s['name'], 'IconActive' => false, 'IconValue' => '', 'Color' => $s['farbe']];
        }
        $this->RegisterVariableInteger('Status', 'Status', [
            'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
            'ICON'         => 'temperature-half',
            'OPTIONS'      => json_encode($optionen)
        ], 0);

        // Eigene Zähler für die Auswertung, im Echtbetrieb im Archiv als Zähler geloggt
        $wert = static fn (string $einheit, int $stellen): array => ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'SUFFIX' => $einheit, 'DIGITS' => $stellen];
        $this->RegisterVariableFloat('Laufzeit', 'Verdichterlaufzeit', $wert(' h', 1), 10);
        $this->RegisterVariableInteger('Starts', 'Verdichterstarts', $wert('', 0), 11);
        $this->RegisterVariableInteger('Abtauvorgaenge', 'Abtauvorgänge', $wert('', 0), 12);
        $this->RegisterVariableFloat('StromKuehlen', 'Strom Kühlen', $wert(' kWh', 2), 13);
    }

    /** Übernimmt die Zuordnungen aus der Tabelle von Version 0.1.1 in die einzelnen Felder. */
    public function Migrate(string $JSONData): string
    {
        $daten = json_decode($JSONData, true);
        if (!isset($daten['configuration']['Zuordnung'])) {
            return '';
        }
        foreach (json_decode((string) $daten['configuration']['Zuordnung'], true) ?? [] as $zeile) {
            if (isset($zeile['Feld'], $zeile['Variable'])) {
                $daten['configuration'][$zeile['Feld']] = (int) $zeile['Variable'];
            }
        }
        unset($daten['configuration']['Zuordnung']);
        return json_encode($daten);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            return;
        }

        // Referenzen und Nachrichten nur anpassen, wo sich etwas geändert hat
        $verknuepft = $this->VerknuepfteVariablen();
        $referenzen = $this->GetReferenceList();
        foreach (array_diff($referenzen, $verknuepft) as $id) {
            $this->UnregisterReference($id);
        }
        foreach (array_diff($verknuepft, $referenzen) as $id) {
            $this->RegisterReference($id);
        }

        $test = $this->ReadPropertyBoolean('Testbetrieb');
        $soll = $test ? [] : $verknuepft;
        $ist = [];
        foreach ($this->GetMessageList() as $sender => $nachrichten) {
            if (in_array(VM_UPDATE, $nachrichten, true)) {
                $ist[] = $sender;
            }
        }
        foreach (array_diff($ist, $soll) as $id) {
            $this->UnregisterMessage($id, VM_UPDATE);
        }
        foreach (array_diff($soll, $ist) as $id) {
            $this->RegisterMessage($id, VM_UPDATE);
        }

        // Den Status kann man nur im Testbetrieb von Hand umschalten
        if ($test) {
            $this->EnableAction('Status');
            if ($this->GetValue('Status') === self::KEINE_DATEN) {
                $this->SetValue('Status', self::HEIZEN);
            }
        } else {
            $this->DisableAction('Status');
        }

        if (!$test) {
            $this->ZaehlerLoggen();
        }

        $this->SetBuffer('Energie', '');
        $this->SetBuffer('Gesendet', '');
        $this->SetBuffer('Lauf', '');
        foreach (self::ZEITRAEUME as $z) {
            $this->SetBuffer('Auswertung_' . $z, '');
        }
        $this->SetTimerInterval('Aktualisieren', $test ? 0 : 60 * 1000);
        $this->SetStatus(count($this->Pruefen()) === 0 ? 102 : 200);
        $this->Aktualisieren();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        if ($Message === VM_UPDATE) {
            $this->Aktualisieren();
        }
    }

    public function GetVisualizationTile(): string
    {
        $html = (string) file_get_contents(__DIR__ . '/module.html');
        $daten = json_encode($this->Daten(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        return $html . '<script>handleMessage(' . $daten . ');</script>';
    }

    /** Liest alle Werte neu und schickt sie an offene Kacheln, aber nur wenn sich etwas geändert hat. */
    public function Aktualisieren(): void
    {
        $daten = json_encode($this->Daten(), JSON_UNESCAPED_UNICODE);
        if ($daten === $this->GetBuffer('Gesendet')) {
            return;
        }
        $this->SetBuffer('Gesendet', $daten);
        $this->UpdateVisualizationValue($daten);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        $test = $this->ReadPropertyBoolean('Testbetrieb');

        if ($Ident === 'Auswertung') {
            $zeitraum = in_array($Value, self::ZEITRAEUME, true) ? $Value : 'woche';
            $this->UpdateVisualizationValue(json_encode(['auswertung' => $this->Auswertung($zeitraum)], JSON_UNESCAPED_UNICODE));
            return;
        }

        if ($Ident === 'Status') {
            if ($test && isset(self::STATUS[(int) $Value])) {
                $this->SetValue('Status', (int) $Value);
                $this->WriteAttributeString('TestSoll', '{}');
                // Bei „Kühlt“ zeigt auch die Auswertung Sommerwerte
                foreach (self::ZEITRAEUME as $z) {
                    $this->SetBuffer('Auswertung_' . $z, '');
                }
                $this->Aktualisieren();
            }
            return;
        }

        if (preg_match('/^Soll(\d)$/', $Ident, $treffer) === 1 && in_array((int) $treffer[1], $this->AktiveRaeume(), true)) {
            $raum = (int) $treffer[1];
            $wert = (float) $Value;
            if ($wert < $this->ReadPropertyFloat('SollMin') || $wert > $this->ReadPropertyFloat('SollMax')) {
                $this->Melden('Sollwert ' . $wert . ' °C liegt außerhalb des erlaubten Bereichs.');
            } elseif ($test) {
                $soll = json_decode($this->ReadAttributeString('TestSoll'), true);
                $soll[(string) $raum] = $wert;
                $this->WriteAttributeString('TestSoll', json_encode($soll));
            } else {
                $this->Schalten($this->ReadPropertyInteger('Raum' . $raum . 'Soll'), $wert, 'Sollwert ' . $this->ReadPropertyString('Raum' . $raum . 'Name'));
            }
            $this->ErneutSenden();
            return;
        }

        if ($Ident === 'Fluester') {
            if ($test) {
                $this->WriteAttributeBoolean('TestFluester', (bool) $Value);
            } else {
                $this->Schalten($this->ReadPropertyInteger('VarFluester'), (bool) $Value, 'Flüsterbetrieb');
            }
            $this->ErneutSenden();
        }
    }

    public function GetConfigurationForm(): string
    {
        $test = $this->ReadPropertyBoolean('Testbetrieb');
        // Bewusst SelectObject statt SelectVariable: Die Konsole durchsucht für jedes offene SelectVariable-Feld bei jeder
        // Live-Meldung alle Objekte nach dem Archiv. Bei 25 Feldern und vielen Meldungen blockiert das den Browser.
        // Dass wirklich eine Variable gewählt ist, prüft Pruefen().
        $variable = static fn (string $name, string $text): array => ['type' => 'SelectObject', 'name' => $name, 'caption' => $text, 'width' => '500px'];
        $zahl = static fn (string $name, string $text, string $einheit, int $stellen = 1): array => ['type' => 'NumberSpinner', 'name' => $name, 'caption' => $text, 'suffix' => $einheit, 'digits' => $stellen];

        $elemente = [];
        foreach ($this->Pruefen() as $fehler) {
            $elemente[] = ['type' => 'Label', 'caption' => 'Bitte prüfen: ' . $fehler, 'bold' => true, 'color' => 0xC8322B];
        }
        $elemente[] = ['type' => 'CheckBox', 'name' => 'Testbetrieb', 'caption' => 'Testbetrieb mit Beispielwerten (es wird nichts geschaltet)'];
        $elemente[] = ['type' => 'Select', 'name' => 'Startansicht', 'caption' => 'Startansicht', 'options' => [
            ['caption' => 'Haus', 'value' => 'haus'],
            ['caption' => 'Ring', 'value' => 'ring']
        ]];
        $elemente[] = ['type' => 'CheckBox', 'name' => 'Ueberschrift', 'caption' => 'Überschrift „Wärmepumpe“ in der Kachel anzeigen'];

        $plaetze = [];
        foreach (self::PLAETZE as $wert => $text) {
            $plaetze[] = ['caption' => $text, 'value' => $wert];
        }
        foreach (array_keys(self::RAEUME) as $i) {
            $lage = $this->ReadPropertyBoolean('Raum' . $i . 'Aktiv') ? self::PLAETZE[$this->ReadPropertyString('Raum' . $i . 'Platz')] ?? '' : 'nicht aktiv';
            $elemente[] = ['type' => 'ExpansionPanel', 'caption' => 'Raum ' . ($i + 1) . ': ' . $this->ReadPropertyString('Raum' . $i . 'Name') . ' (' . $lage . ')', 'items' => [
                ['type' => 'CheckBox', 'name' => 'Raum' . $i . 'Aktiv', 'caption' => 'Raum anzeigen'],
                ['type' => 'ValidationTextBox', 'name' => 'Raum' . $i . 'Name', 'caption' => 'Name'],
                ['type' => 'Select', 'name' => 'Raum' . $i . 'Platz', 'caption' => 'Position im Haus', 'options' => $plaetze],
                ['type' => 'Label', 'caption' => 'Ist ein Raum auf seiner Etage allein, füllt er sie ganz aus.'],
                $variable('Raum' . $i . 'Ist', 'Raumtemperatur'),
                $variable('Raum' . $i . 'Soll', 'Solltemperatur (mit Aktion)'),
                $variable('Raum' . $i . 'Ein', 'Innengerät eingeschaltet'),
                $variable('Raum' . $i . 'Modus', 'Betriebsart des Innengeräts'),
                $variable('Raum' . $i . 'Tauscher', 'Temperatur Wärmetauscher (Faikout: liquid)')
            ]];
        }

        $elemente[] = ['type' => 'ExpansionPanel', 'caption' => 'Außengerät und Status', 'items' => [
            $variable('VarAussen', 'Außentemperatur'),
            $variable('VarVerdichter', 'Verdichter (Faikout: comp), über 0 heißt läuft'),
            $variable('VarLeistung', 'Wirkleistung in W, falls kein Verdichterwert da ist'),
            $zahl('LeistungSchwelle', 'Läuft ab', ' W', 0),
            $variable('VarErreichbar', 'Messgerät erreichbar'),
            $zahl('MaxAlter', 'Werte gelten als veraltet nach (0 = nie)', ' min', 0),
            $variable('VarStoerung', 'Störung'),
            ['type' => 'RowLayout', 'items' => [
                ['type' => 'ValidationTextBox', 'name' => 'WertHeizen', 'caption' => 'Betriebsart: Wert für Heizen'],
                ['type' => 'ValidationTextBox', 'name' => 'WertKuehlen', 'caption' => 'Betriebsart: Wert für Kühlen']
            ]],
            $variable('VarAbtauen', 'Abtauen (falls vorhanden)'),
            ['type' => 'CheckBox', 'name' => 'AbtauenHerleiten', 'caption' => 'Abtauen herleiten: Heizbetrieb, Verdichter läuft, Wärmetauscher im Raum wird kalt'],
            $zahl('AbtauenGrenze', 'Wärmetauscher gilt als kalt unter', ' °C')
        ]];
        $elemente[] = ['type' => 'ExpansionPanel', 'caption' => 'Energie und Arbeitszahl', 'items' => [
            ['type' => 'Label', 'caption' => 'Zähler in kWh. Jede Variable muss im Archiv als Zähler geloggt sein.'],
            ['type' => 'Label', 'caption' => 'Für die Auswertung zusätzlich im Archiv loggen: Außentemperatur und Leistung (Standard).'],
            ['type' => 'Label', 'caption' => 'Den Strom fürs Kühlen zählt das Modul selbst mit. Dafür muss bei den Räumen die Betriebsart eingetragen sein.'],
            $variable('VarStrom', 'Stromzähler Außengerät'),
            $variable('VarWaerme', 'Wärmemenge Heizen'),
            $variable('VarKaelte', 'Wärmemenge Kühlen')
        ]];
        $elemente[] = ['type' => 'ExpansionPanel', 'caption' => 'Bedienung', 'items' => [
            $variable('VarFluester', 'Flüsterbetrieb (mit Aktion)'),
            $zahl('SollMin', 'Kleinster Sollwert', ' °C'),
            $zahl('SollMax', 'Größter Sollwert', ' °C')
        ]];

        $aktionen = [];
        if ($test) {
            $aktionen[] = ['type' => 'Label', 'caption' => 'Testbetrieb: Status in der Kachel umschalten. Bei „Kühlt“ zeigt auch die Auswertung Sommerwerte.'];
            $knoepfe = [];
            foreach (self::STATUS as $wert => $s) {
                $knoepfe[] = ['type' => 'Button', 'caption' => $s['name'], 'onClick' => 'IPS_RequestAction($id, \'Status\', ' . $wert . ');'];
            }
            $aktionen[] = ['type' => 'RowLayout', 'items' => $knoepfe];
        }

        return json_encode([
            'elements' => $elemente,
            'actions'  => $aktionen,
            'status'   => [
                ['code' => 102, 'icon' => 'active', 'caption' => $test ? 'Testbetrieb mit Beispielwerten' : 'Aktiv'],
                ['code' => 200, 'icon' => 'error', 'caption' => 'Bitte die Hinweise oben im Formular prüfen']
            ]
        ]);
    }

    // ---------------------------------------------------------------- Daten für die Kachel

    private function Daten(): array
    {
        $daten = $this->ReadPropertyBoolean('Testbetrieb') ? $this->Testdaten() : $this->Echtdaten();
        return $daten + [
            'test'     => $this->ReadPropertyBoolean('Testbetrieb'),
            'start'    => $this->ReadPropertyString('Startansicht'),
            'titel'    => $this->ReadPropertyBoolean('Ueberschrift'),
            'sollMin'  => $this->ReadPropertyFloat('SollMin'),
            'sollMax'  => $this->ReadPropertyFloat('SollMax')
        ];
    }

    private function Echtdaten(): array
    {
        $raeume = [];
        foreach ($this->Plaetze() as $i => $platz) {
            $sollID = $this->ReadPropertyInteger('Raum' . $i . 'Soll');
            $raeume[] = [
                'nr'       => $i,
                'platz'    => $platz,
                'name'     => $this->ReadPropertyString('Raum' . $i . 'Name'),
                'ist'      => $this->Zahl('Raum' . $i . 'Ist'),
                'soll'     => $this->Zahl('Raum' . $i . 'Soll'),
                'schritt'  => $this->Existiert($sollID) && IPS_GetVariable($sollID)['VariableType'] === VARIABLETYPE_INTEGER ? 1 : 0.5,
                'bedienbar' => $this->Existiert($sollID) && HasAction($sollID)
            ];
        }

        $status = $this->StatusErmitteln();
        if ($this->GetValue('Status') !== $status) {
            $this->SetValue('Status', $status);
        }
        // Timer und Variablenmeldungen können gleichzeitig kommen, sonst würde doppelt gezählt
        $sperre = 'WPA_Zaehler_' . $this->InstanceID;
        if (IPS_SemaphoreEnter($sperre, 1000)) {
            try {
                $this->Zaehlen($status);
                $this->StromZuordnen($status);
            } finally {
                IPS_SemaphoreLeave($sperre);
            }
        }

        $energie = $this->Energie();
        $kuehlen = $energie['kaelte'] !== null && $energie['kaelte'] > 0 && !($energie['waerme'] > 0);
        $nutzen = $kuehlen ? $energie['kaelte'] : $energie['waerme'];
        // An Tagen mit Heizen und Kühlen lässt sich der Strom nicht aufteilen, dann gibt es keine Arbeitszahl
        $gemischt = $energie['waerme'] > 0 && $energie['kaelte'] > 0;

        $fluesterID = $this->ReadPropertyInteger('VarFluester');
        return $this->Zusammenstellen(
            $status,
            $this->Zahl('VarAussen'),
            $raeume,
            $energie['strom'],
            $gemischt ? null : $nutzen,
            $kuehlen,
            $this->Existiert($fluesterID) ? (bool) GetValue($fluesterID) : null,
            $this->Existiert($fluesterID) && HasAction($fluesterID)
        );
    }

    private function Testdaten(): array
    {
        $szenen = [
            self::HEIZEN      => [2.5, [21.1, 21.3, 18.1, 20.6], [21.0, 21.5, 18.0, 20.5]],
            self::KUEHLEN     => [29.5, [23.6, 24.2, 21.4, 24.4], [23.5, 24.0, 21.0, 24.0]],
            self::ABTAUEN     => [0.8, [20.9, 21.2, 18.0, 20.4], [21.0, 21.5, 18.0, 20.5]],
            self::STANDBY     => [12.5, [21.6, 21.8, 18.9, 21.2], [21.0, 21.5, 18.0, 20.5]],
            self::STOERUNG    => [2.5, [19.4, 19.7, 17.2, 18.8], [21.0, 21.5, 18.0, 20.5]],
            self::LAEUFT      => [2.5, [21.1, 21.3, 18.1, 20.6], [21.0, 21.5, 18.0, 20.5]],
            self::KEINE_DATEN => [null, [null, null, null, null], [null, null, null, null]]
        ];
        $status = $this->GetValue('Status');
        [$aussen, $ist, $soll] = $szenen[$status] ?? $szenen[self::HEIZEN];
        $gemerkt = json_decode($this->ReadAttributeString('TestSoll'), true);

        $raeume = [];
        foreach ($this->Plaetze() as $i => $platz) {
            $raeume[] = [
                'nr'        => $i,
                'platz'     => $platz,
                'name'      => $this->ReadPropertyString('Raum' . $i . 'Name'),
                'ist'       => $ist[$i],
                'soll'      => $gemerkt[(string) $i] ?? $soll[$i],
                'schritt'   => 0.5,
                'bedienbar' => $soll[$i] !== null
            ];
        }
        $kuehlen = $status === self::KUEHLEN;
        $leer = $status === self::KEINE_DATEN;
        return $this->Zusammenstellen(
            $status,
            $aussen,
            $raeume,
            $leer ? null : ($kuehlen ? 2.1 : 8.6),
            $leer ? null : ($kuehlen ? 9.7 : 31.5),
            $kuehlen,
            $this->ReadAttributeBoolean('TestFluester'),
            true
        );
    }

    private function Zusammenstellen(int $status, ?float $aussen, array $raeume, ?float $strom, ?float $nutzen, bool $kuehlen, ?bool $fluester, bool $fluesterBedienbar): array
    {
        $az = $strom !== null && $nutzen !== null && $strom >= 0.1 && $nutzen > 0 ? round($nutzen / $strom, 1) : null;
        return [
            'status'   => self::STATUS[$status]['key'],
            'label'    => self::STATUS[$status]['name'],
            'zeile'    => $this->Satz($status, $raeume, $strom, $az, $kuehlen),
            'aussen'   => $aussen === null ? null : round($aussen, 1),
            'raeume'   => array_map(static function (array $r): array {
                $r['ist'] = $r['ist'] === null ? null : round($r['ist'], 1);
                $r['soll'] = $r['soll'] === null ? null : round($r['soll'], 1);
                return $r;
            }, $raeume),
            'strom'    => $strom === null ? null : round($strom, 1),
            'nutzen'   => $nutzen === null ? null : round($nutzen, 1),
            'az'       => $az,
            'kaelte'   => $kuehlen,
            'fluester' => $fluester,
            'fluesterBedienbar' => $fluesterBedienbar
        ];
    }

    private function Satz(int $status, array $raeume, ?float $strom, ?float $az, bool $kuehlen): string
    {
        $text = static fn (float $w): string => number_format($w, 1, ',', '.');
        switch ($status) {
            case self::KEINE_DATEN:
                return 'Keine aktuellen Daten vom Außengerät';
            case self::STOERUNG:
                return 'Störung, bitte Außengerät prüfen';
            case self::ABTAUEN:
                return 'Taut kurz ab und heizt danach weiter';
            case self::STANDBY:
                foreach ($raeume as $r) {
                    if ($r['ist'] === null || $r['soll'] === null || $r['ist'] < $r['soll'] - 0.3) {
                        return 'Wärmepumpe pausiert gerade';
                    }
                }
                return count($raeume) > 0 ? 'Alle Räume sind warm genug' : 'Wärmepumpe pausiert gerade';
        }
        if ($az !== null) {
            return $kuehlen
                ? 'Heute: 1 kWh Strom holt ' . $text($az) . ' kWh Wärme aus dem Haus'
                : 'Heute: aus 1 kWh Strom werden ' . $text($az) . ' kWh Wärme';
        }
        return $strom === null ? '' : 'Heute: ' . $text($strom) . ' kWh Strom';
    }

    // ---------------------------------------------------------------- Status

    private function StatusErmitteln(): int
    {
        $erreichbar = $this->ReadPropertyInteger('VarErreichbar');
        if ($this->Existiert($erreichbar) && !GetValue($erreichbar)) {
            return self::KEINE_DATEN;
        }

        $verdichter = $this->ReadPropertyInteger('VarVerdichter');
        $leistung = $this->ReadPropertyInteger('VarLeistung');
        $quelle = $this->Existiert($verdichter) ? $verdichter : $leistung;
        if (!$this->Existiert($quelle)) {
            return self::KEINE_DATEN;
        }
        $maxAlter = $this->ReadPropertyInteger('MaxAlter');
        if ($maxAlter > 0 && time() - IPS_GetVariable($quelle)['VariableUpdated'] > $maxAlter * 60) {
            return self::KEINE_DATEN;
        }

        $stoerung = $this->ReadPropertyInteger('VarStoerung');
        if ($this->Existiert($stoerung) && !in_array(GetValue($stoerung), [false, 0, 0.0, '', '0'], true)) {
            return self::STOERUNG;
        }

        $abtauen = $this->ReadPropertyInteger('VarAbtauen');
        if ($this->Existiert($abtauen) && GetValue($abtauen)) {
            return self::ABTAUEN;
        }

        $laeuft = (float) GetValue($quelle) > ($quelle === $verdichter ? 0.0 : $this->ReadPropertyFloat('LeistungSchwelle'));
        if (!$laeuft) {
            return self::STANDBY;
        }

        // Alle Innengeräte hängen an einem Außengerät, deshalb genügt ein eingeschaltetes Gerät für die Betriebsart
        $heizen = false;
        $kuehlen = false;
        $tauscherKalt = false;
        foreach ($this->AktiveRaeume() as $i) {
            $ein = $this->ReadPropertyInteger('Raum' . $i . 'Ein');
            $modus = $this->ReadPropertyInteger('Raum' . $i . 'Modus');
            if (!$this->Existiert($modus) || ($this->Existiert($ein) && !GetValue($ein))) {
                continue;
            }
            $wert = mb_strtolower(trim((string) GetValue($modus)));
            if ($wert === mb_strtolower(trim($this->ReadPropertyString('WertHeizen')))) {
                $heizen = true;
                $tauscher = $this->Zahl('Raum' . $i . 'Tauscher');
                $tauscherKalt = $tauscherKalt || ($tauscher !== null && $tauscher < $this->ReadPropertyFloat('AbtauenGrenze'));
            } elseif ($wert === mb_strtolower(trim($this->ReadPropertyString('WertKuehlen')))) {
                $kuehlen = true;
            }
        }
        if ($heizen) {
            return $tauscherKalt && $this->ReadPropertyBoolean('AbtauenHerleiten') ? self::ABTAUEN : self::HEIZEN;
        }
        return $kuehlen ? self::KUEHLEN : self::LAEUFT;
    }

    // ---------------------------------------------------------------- Energie

    /** Tageswerte aus dem Archiv, höchstens einmal pro Minute neu gelesen. */
    private function Energie(): array
    {
        $puffer = json_decode($this->GetBuffer('Energie'), true);
        if (is_array($puffer) && time() - $puffer['zeit'] < 55 && $puffer['tag'] === date('Ymd')) {
            return $puffer['werte'];
        }
        $werte = [
            'strom'  => $this->Tageswert('VarStrom'),
            'waerme' => $this->Tageswert('VarWaerme'),
            'kaelte' => $this->Tageswert('VarKaelte')
        ];
        $this->SetBuffer('Energie', json_encode(['zeit' => time(), 'tag' => date('Ymd'), 'werte' => $werte]));
        return $werte;
    }

    private function Tageswert(string $eigenschaft): ?float
    {
        $id = $this->ReadPropertyInteger($eigenschaft);
        if (!$this->Existiert($id) || !$this->AlsZaehlerGeloggt($id)) {
            return null;
        }
        $werte = AC_GetAggregatedValues($this->ArchivID(), $id, 1, strtotime('today'), time(), 1);
        return is_array($werte) && count($werte) > 0 ? (float) $werte[0]['Avg'] : 0.0;
    }

    private function AlsZaehlerGeloggt(int $id): bool
    {
        $archiv = $this->ArchivID();
        return AC_GetLoggingStatus($archiv, $id) && AC_GetAggregationType($archiv, $id) === 1;
    }

    private function ArchivID(): int
    {
        return IPS_GetInstanceListByModuleID(self::ARCHIV)[0];
    }

    // ---------------------------------------------------------------- Auswertung

    /** Zählt Laufzeit, Starts und Abtauvorgänge des Verdichters mit. Läuft nur im Echtbetrieb. */
    private function Zaehlen(int $status): void
    {
        if ($status === self::KEINE_DATEN) {
            // Ohne Daten weiß man nicht, was passiert ist: nichts zählen und neu anfangen
            $this->SetBuffer('Lauf', '');
            return;
        }
        $laeuft = in_array($status, [self::HEIZEN, self::KUEHLEN, self::ABTAUEN, self::LAEUFT], true);
        $abtauen = $status === self::ABTAUEN;
        $jetzt = time();
        $vorher = json_decode($this->GetBuffer('Lauf'), true);
        $offen = 0.0;

        if (is_array($vorher)) {
            $offen = (float) $vorher['offen'];
            if ($vorher['laeuft']) {
                // Lücken über 10 Minuten zählen nicht als Laufzeit
                $offen += min(600, max(0, $jetzt - (int) $vorher['zeit']));
            }
            if (!$vorher['laeuft'] && $laeuft) {
                $this->SetValue('Starts', $this->GetValue('Starts') + 1);
            }
            if (!$vorher['abtauen'] && $abtauen) {
                $this->SetValue('Abtauvorgaenge', $this->GetValue('Abtauvorgaenge') + 1);
            }
        }
        // Laufzeit höchstens einmal pro Minute schreiben, damit das Archiv nicht bei jeder Meldung wächst
        if ($offen >= 60 || ($offen > 0 && !$laeuft)) {
            $this->SetValue('Laufzeit', round($this->GetValue('Laufzeit') + $offen / 3600, 4));
            $offen = 0.0;
        }
        $this->SetBuffer('Lauf', json_encode(['laeuft' => $laeuft, 'abtauen' => $abtauen, 'zeit' => $jetzt, 'offen' => $offen]));
    }

    /**
     * Zählt den Strom mit, der im Kühlbetrieb verbraucht wurde. Der Rest des Stromzählers gehört zum Heizen.
     * Stand-by, Störung und unbekannte Betriebsart zählen zu der Betriebsart, die zuletzt lief.
     */
    private function StromZuordnen(int $status): void
    {
        $art = $this->ReadAttributeString('Betriebsart');
        $neu = match ($status) {
            self::HEIZEN, self::ABTAUEN => 'heizen',
            self::KUEHLEN               => 'kuehlen',
            default                     => $art
        };
        if ($neu !== $art) {
            $this->WriteAttributeString('Betriebsart', $neu);
        }

        $id = $this->ReadPropertyInteger('VarStrom');
        $stand = $this->Zahl('VarStrom');
        if ($stand === null) {
            $this->SetBuffer('Stromstand', '');
            return;
        }
        $vorher = json_decode($this->GetBuffer('Stromstand'), true);
        $jetzt = time();
        // Neuer oder zurückgesetzter Zähler: ab dem aktuellen Stand weiterzählen
        if (is_array($vorher) && $vorher['id'] === $id && $stand >= $vorher['stand']) {
            if ($neu === $art && $jetzt - $vorher['zeit'] < 60) {
                return;
            }
            // Der Verbrauch seit dem letzten Stand gehört zur Betriebsart, die bis jetzt galt
            if ($art === 'kuehlen' && $stand > $vorher['stand']) {
                $this->SetValue('StromKuehlen', round($this->GetValue('StromKuehlen') + $stand - $vorher['stand'], 4));
            }
        }
        $this->SetBuffer('Stromstand', json_encode(['id' => $id, 'stand' => $stand, 'zeit' => $jetzt]));
    }

    /** Schaltet das Logging als Zähler für die eigenen Zählervariablen ein, falls es noch aus ist. */
    private function ZaehlerLoggen(): void
    {
        $archiv = $this->ArchivID();
        $geaendert = false;
        foreach (self::ZAEHLER as $ident) {
            $id = $this->GetIDForIdent($ident);
            if (!AC_GetLoggingStatus($archiv, $id)) {
                AC_SetLoggingStatus($archiv, $id, true);
                AC_SetAggregationType($archiv, $id, 1);
                $geaendert = true;
            }
        }
        if ($geaendert) {
            IPS_ApplyChanges($archiv);
        }
    }

    /** Auswertung für einen Zeitraum, höchstens einmal pro Minute neu berechnet. */
    private function Auswertung(string $zeitraum): array
    {
        $puffer = json_decode($this->GetBuffer('Auswertung_' . $zeitraum), true);
        if (is_array($puffer) && time() - $puffer['zeit'] < 60) {
            return $puffer['werte'];
        }
        $plan = $this->Plan($zeitraum, time());
        $werte = $this->ReadPropertyBoolean('Testbetrieb') ? $this->Testauswertung($plan) : $this->Echtauswertung($plan);
        $werte = $this->Zusammenfassen($plan, $werte);
        $this->SetBuffer('Auswertung_' . $zeitraum, json_encode(['zeit' => time(), 'werte' => $werte]));
        return $werte;
    }

    /** Zeitraster eines Zeitraums: Aggregationsstufe des Archivs und die einzelnen Balken. */
    private function Plan(string $zeitraum, int $jetzt): array
    {
        [$j, $n, $t] = array_map('intval', explode(' ', date('Y n j', $jetzt)));
        $balken = [];
        switch ($zeitraum) {
            case 'tag':
                for ($h = 0; $h < 24; $h++) {
                    $balken[] = ['start' => mktime($h, 0, 0, $n, $t, $j), 'l' => $h % 6 === 0 ? (string) $h : '', 'lang' => $h . ' bis ' . ($h + 1) . ' Uhr'];
                }
                return ['zeitraum' => 'tag', 'stufe' => 0, 'format' => 'YmdH', 'balken' => $balken, 'bis' => mktime(0, 0, 0, $n, $t + 1, $j) - 1,
                    'je' => 'Stunde', 'kurz' => 'heute'];
            case 'monat':
                $tage = (int) date('t', $jetzt);
                for ($d = 1; $d <= $tage; $d++) {
                    $balken[] = ['start' => mktime(0, 0, 0, $n, $d, $j), 'l' => in_array($d, [1, 8, 15, 22, 29], true) ? (string) $d : '', 'lang' => $d . '. ' . self::MONATE[$n - 1]];
                }
                return ['zeitraum' => 'monat', 'stufe' => 1, 'format' => 'Ymd', 'balken' => $balken, 'bis' => mktime(0, 0, 0, $n + 1, 1, $j) - 1,
                    'je' => 'Tag', 'kurz' => self::MONATE[$n - 1]];
            case 'jahr':
                for ($i = 11; $i >= 0; $i--) {
                    $start = mktime(0, 0, 0, $n - $i, 1, $j);
                    $monat = (int) date('n', $start);
                    $balken[] = ['start' => $start, 'monat' => $monat, 'l' => mb_substr(self::MONATE[$monat - 1], 0, 3), 'lang' => self::MONATE[$monat - 1] . ' ' . date('Y', $start)];
                }
                return ['zeitraum' => 'jahr', 'stufe' => 3, 'format' => 'Ym', 'balken' => $balken, 'bis' => mktime(0, 0, 0, $n + 1, 1, $j) - 1,
                    'je' => 'Monat', 'kurz' => 'letzte 12 Monate'];
            default:
                for ($i = 6; $i >= 0; $i--) {
                    $start = mktime(0, 0, 0, $n, $t - $i, $j);
                    $tag = self::TAGE[(int) date('w', $start)];
                    $balken[] = ['start' => $start, 'l' => $tag, 'lang' => $tag . ', ' . date('d.m.', $start)];
                }
                return ['zeitraum' => 'woche', 'stufe' => 1, 'format' => 'Ymd', 'balken' => $balken, 'bis' => mktime(0, 0, 0, $n, $t + 1, $j) - 1,
                    'je' => 'Tag', 'kurz' => 'letzte 7 Tage'];
        }
    }

    private function Echtauswertung(array $plan): array
    {
        $von = $plan['balken'][0]['start'];
        $bis = $plan['bis'];
        $reihe = fn (int $id, string $feld, bool $zaehler): ?array => $this->Werte($id, $plan['stufe'], $von, $bis, $feld, $plan['format'], $zaehler);
        $strom = $reihe($this->ReadPropertyInteger('VarStrom'), 'Avg', true);
        $waerme = $reihe($this->ReadPropertyInteger('VarWaerme'), 'Avg', true);
        $kaelte = $reihe($this->ReadPropertyInteger('VarKaelte'), 'Avg', true);
        $aussen = $reihe($this->ReadPropertyInteger('VarAussen'), 'Avg', false);
        $stromKuehlen = $reihe($this->GetIDForIdent('StromKuehlen'), 'Avg', true) ?? [];
        $leistung = $this->ReadPropertyInteger('VarLeistung');

        $balken = [];
        foreach ($plan['balken'] as $b) {
            $schluessel = date($plan['format'], $b['start']);
            $vorbei = $b['start'] <= time();
            $gesamt = $vorbei && $strom !== null ? ($strom[$schluessel] ?? 0.0) : null;
            [$heiz, $kuehl] = $gesamt === null ? [null, null] : $this->Aufteilen($gesamt, $stromKuehlen[$schluessel] ?? 0.0);
            $balken[] = [
                'l'      => $b['l'],
                'lang'   => $b['lang'],
                'heiz'   => $heiz,
                'kuehl'  => $kuehl,
                'waerme' => $vorbei && $waerme !== null ? ($waerme[$schluessel] ?? 0.0) : null,
                'kaelte' => $vorbei && $kaelte !== null ? ($kaelte[$schluessel] ?? 0.0) : null,
                'aussen' => $aussen[$schluessel] ?? null
            ];
        }

        $summe = function (string $ident) use ($reihe): ?float {
            $werte = $reihe($this->GetIDForIdent($ident), 'Avg', true);
            return $werte === null ? null : array_sum($werte);
        };
        $temperaturen = array_values(array_filter(array_column($balken, 'aussen'), static fn ($w): bool => $w !== null));
        $spitzen = $reihe($leistung, 'Max', false);
        // Stand-by: kleinster Stundenmittelwert der Leistung, höchstens über die letzten 31 Tage
        $stunden = $this->Werte($leistung, 0, max($von, time() - 31 * 86400), min($bis, time()), 'Avg', 'YmdH', false);

        return [
            'balken'   => $balken,
            'waermeDa' => $waerme !== null,
            'kaelteDa' => $kaelte !== null,
            'gesamt'   => $this->Gesamtarbeitszahlen(),
            'technik'  => [
                'lauf'    => $summe('Laufzeit'),
                'starts'  => ($w = $summe('Starts')) === null ? null : (int) round($w),
                'abtau'   => ($w = $summe('Abtauvorgaenge')) === null ? null : (int) round($w),
                'aussen'  => count($temperaturen) > 0 ? array_sum($temperaturen) / count($temperaturen) : null,
                'spitze'  => $spitzen === null || count($spitzen) === 0 ? null : max($spitzen) / 1000,
                'standby' => $stunden === null || count($stunden) === 0 ? null : max(0.0, min($stunden))
            ]
        ];
    }

    /**
     * Teilt den Strom eines Abschnitts in Heizen und Kühlen.
     * Die beiden Zähler werden nicht im selben Moment geschrieben, deshalb zählen Reste bis 0,05 kWh zur anderen Seite.
     *
     * @return array{0: float, 1: float}
     */
    private function Aufteilen(float $gesamt, float $kuehlen): array
    {
        $kuehlen = min($gesamt, max(0.0, $kuehlen));
        if ($kuehlen < $gesamt / 2) {
            $kuehlen = $kuehlen <= 0.05 ? 0.0 : $kuehlen;
        } elseif ($gesamt - $kuehlen <= 0.05) {
            $kuehlen = $gesamt;
        }
        return [$gesamt - $kuehlen, $kuehlen];
    }

    /** Arbeitszahlen für Heizen und Kühlen über alle aufgezeichneten Monate. Einmal pro Stunde neu. */
    private function Gesamtarbeitszahlen(): array
    {
        $puffer = json_decode($this->GetBuffer('Gesamtarbeitszahlen'), true);
        if (is_array($puffer) && time() - $puffer['zeit'] < 3600) {
            return $puffer['wert'];
        }
        $reihe = fn (int $id): array => $this->Werte($id, 3, 0, time(), 'Avg', 'Ym', true) ?? [];
        $strom = $reihe($this->ReadPropertyInteger('VarStrom'));
        $stromKuehlen = $reihe($this->GetIDForIdent('StromKuehlen'));
        $wert = [];
        foreach (['heizen' => 'VarWaerme', 'kuehlen' => 'VarKaelte'] as $art => $eigenschaft) {
            $s = 0.0;
            $m = 0.0;
            foreach ($reihe($this->ReadPropertyInteger($eigenschaft)) as $monat => $menge) {
                $anteil = $this->Aufteilen($strom[$monat] ?? 0.0, $stromKuehlen[$monat] ?? 0.0)[$art === 'heizen' ? 0 : 1];
                if ($menge > 0 && $anteil > 0) {
                    $s += $anteil;
                    $m += $menge;
                }
            }
            $wert[$art] = $s >= 1 ? $m / $s : null;
        }
        $this->SetBuffer('Gesamtarbeitszahlen', json_encode(['zeit' => time(), 'wert' => $wert]));
        return $wert;
    }

    /**
     * Aggregierte Archivwerte einer Variable, nach Zeitschlüssel.
     *
     * @return array<string, float>|null null, wenn die Variable fehlt oder nicht passend geloggt ist
     */
    private function Werte(int $id, int $stufe, int $von, int $bis, string $feld, string $format, bool $zaehler): ?array
    {
        if (!$this->Existiert($id)) {
            return null;
        }
        $archiv = $this->ArchivID();
        if (!AC_GetLoggingStatus($archiv, $id) || ($zaehler && AC_GetAggregationType($archiv, $id) !== 1)) {
            return null;
        }
        try {
            $zeilen = @AC_GetAggregatedValues($archiv, $id, $stufe, $von, $bis, 0);
        } catch (Throwable $e) {
            $zeilen = [];
        }
        $werte = [];
        foreach (is_array($zeilen) ? $zeilen : [] as $zeile) {
            $werte[date($format, (int) $zeile['TimeStamp'])] = (float) $zeile[$feld];
        }
        return $werte;
    }

    /** Beispielwerte für den Testbetrieb. Beim Status „Kühlt“ zeigen Tag, Woche und Monat Sommerwerte. */
    private function Testauswertung(array $plan): array
    {
        // Je Monat: Strom Heizen, Arbeitszahl Heizen, Strom Kühlen, Arbeitszahl Kühlen, Außentemperatur
        $monate = [
            1 => [300, 3.3, 0, 0, 1.4], [240, 3.5, 0, 0, 2.6], [170, 3.9, 0, 0, 6.1], [80, 4.3, 0, 0, 9.8], [20, 4.6, 6, 5.2, 13.7], [0, 0, 28, 4.9, 17.1],
            [0, 0, 46, 4.5, 19.3], [0, 0, 41, 4.6, 18.8], [25, 4.6, 12, 5.0, 14.9], [120, 4.1, 0, 0, 10.2], [210, 3.7, 0, 0, 5.6], [290, 3.4, 0, 0, 2.9]
        ];
        $zeitraum = $plan['zeitraum'];
        $anzahl = count($plan['balken']);

        if ($zeitraum === 'jahr') {
            $reihe = array_map(static fn (array $b): array => $monate[$b['monat']], $plan['balken']);
            $technik = [2560, 1180, 410, 10.2, 2.31, 18];
        } elseif ($this->GetValue('Status') === self::KUEHLEN) {
            $tag = static function (float $aussen): array {
                $strom = max(0.43, 0.36 * ($aussen - 16.5));
                return [0, 0, $strom, min(5.4, 6.6 - 0.09 * $aussen), $aussen];
            };
            $reihe = match ($zeitraum) {
                'tag'   => array_map(static function (int $h): array {
                    $aussen = 23.5 + 6.5 * cos(($h - 16) / 24 * 2 * M_PI);
                    return [0, 0, $h >= 10 && $h <= 22 ? 0.09 + 0.19 * sin(($h - 9) / 14 * M_PI) : 0.018, $h >= 10 && $h <= 22 ? 6.6 - 0.075 * $aussen : 0, $aussen];
                }, range(0, 23)),
                'monat' => array_map(static fn (int $d): array => $tag(21 + 4.5 * sin($d / 3.6)), range(1, $anzahl)),
                default => array_map($tag, [19.5, 22.1, 25.0, 26.3, 24.2, 20.4, 18.6])
            };
            $technik = ['tag' => [11.4, 4, 0, 23.5, 0.52, 18], 'woche' => [59, 26, 0, 22.3, 0.74, 18], 'monat' => [232, 104, 0, 21.0, 0.81, 18]][$zeitraum];
        } else {
            $reihe = match ($zeitraum) {
                'tag'   => array_map(static function (int $h): array {
                    $welle = cos(($h - 4) / 24 * 2 * M_PI);
                    return [0.36 + 0.08 * $welle, 3.72 - 0.28 * $welle, 0, 0, 2.5 - 2.4 * $welle];
                }, range(0, 23)),
                'monat' => array_map(static function (int $d): array {
                    $aussen = 5.5 + 3.2 * sin($d / 3.6) - $d * 0.12;
                    return [7.4 + 0.55 * (4 - $aussen), min(4.4, max(2.8, 3.45 + 0.09 * $aussen)), 0, 0, $aussen];
                }, range(1, $anzahl)),
                default => [[7.9, 3.8, 0, 0, 3.1], [9.1, 3.6, 0, 0, 1.2], [11.6, 3.1, 0, 0, -2.4], [10.0, 3.4, 0, 0, 0.5], [8.6, 3.7, 0, 0, 2.5], [7.0, 4.0, 0, 0, 4.8], [6.2, 4.2, 0, 0, 6.0]]
            };
            $technik = ['tag' => [14.2, 6, 3, 2.5, 1.42, 18], 'woche' => [88, 37, 19, 2.2, 1.86, 18], 'monat' => [341, 152, 71, 3.4, 2.10, 19]][$zeitraum];
        }

        $balken = [];
        foreach ($plan['balken'] as $i => $b) {
            [$heiz, $azHeiz, $kuehl, $azKuehl, $aussen] = $reihe[$i];
            $balken[] = ['l' => $b['l'], 'lang' => $b['lang'], 'heiz' => (float) $heiz, 'kuehl' => (float) $kuehl, 'waerme' => (float) $heiz * $azHeiz, 'kaelte' => (float) $kuehl * $azKuehl, 'aussen' => $aussen];
        }
        $gesamt = static fn (int $s): float => array_sum(array_map(static fn (array $m): float => $m[$s] * $m[$s + 1], $monate)) / array_sum(array_column($monate, $s));
        return [
            'balken'   => $balken,
            'waermeDa' => true,
            'kaelteDa' => true,
            'gesamt'   => ['heizen' => $gesamt(0), 'kuehlen' => $gesamt(2)],
            'technik'  => array_combine(['lauf', 'starts', 'abtau', 'aussen', 'spitze', 'standby'], $technik)
        ];
    }

    /** Rechnet Summen und Arbeitszahlen, getrennt nach Heizen und Kühlen. */
    private function Zusammenfassen(array $plan, array $werte): array
    {
        $rund = static fn (?float $w, int $stellen): ?float => $w === null ? null : round($w, $stellen);
        $da = ['heizen' => $werte['waermeDa'], 'kuehlen' => $werte['kaelteDa']];
        $summe = [];
        foreach (array_keys($da) as $art) {
            // azStrom und azMenge: nur Abschnitte, für die beide Werte vorliegen
            $summe[$art] = ['strom' => 0.0, 'menge' => 0.0, 'azStrom' => 0.0, 'azMenge' => 0.0];
        }
        $stromDa = false;
        $balken = [];
        foreach ($werte['balken'] as $b) {
            $neu = ['l' => $b['l'], 'lang' => $b['lang'], 'aussen' => $rund($b['aussen'], 1), 'heizen' => null, 'kuehlen' => null];
            foreach (['heizen' => ['heiz', 'waerme'], 'kuehlen' => ['kuehl', 'kaelte']] as $art => [$feldStrom, $feldMenge]) {
                $strom = $b[$feldStrom];
                if ($strom === null) {
                    continue;
                }
                $stromDa = true;
                $menge = (float) $b[$feldMenge];
                $summe[$art]['strom'] += $strom;
                $summe[$art]['menge'] += $menge;
                $az = null;
                if ($menge > 0 && $strom >= 0.05) {
                    $az = round($menge / $strom, 1);
                    $summe[$art]['azStrom'] += $strom;
                    $summe[$art]['azMenge'] += $menge;
                }
                // Umwelt: beim Heizen die Wärme aus der Luft, beim Kühlen die Wärme aus dem Haus
                $umwelt = $az === null ? 0.0 : ($art === 'heizen' ? max(0.0, $menge - $strom) : $menge);
                $neu[$art] = ['strom' => round($strom, 3), 'menge' => round($menge, 3), 'umwelt' => round($umwelt, 3), 'az' => $az];
            }
            $balken[] = $neu;
        }

        $laeuft = array_keys(array_filter($summe, static fn (array $s): bool => $s['strom'] > 0 || $s['menge'] > 0));
        $modus = count($laeuft) === 2 ? 'beides' : ($laeuft[0] ?? 'heizen');
        $mitMenge = count(array_filter($modus === 'beides' ? $summe : [$summe[$modus]], static fn (array $s): bool => $s['azMenge'] > 0)) > 0;
        $titel = match ($modus) {
            'beides'  => $mitMenge ? 'Heizen und Kühlen' : 'Strom',
            'kuehlen' => $mitMenge ? 'Kühlen' : 'Strom zum Kühlen',
            default   => $mitMenge || $da['heizen'] ? 'Wärme' : 'Strom'
        };
        $teil = static function (string $art) use ($summe, $da, $stromDa, $werte, $rund): array {
            $s = $summe[$art];
            return [
                'strom'  => $stromDa ? round($s['strom'], 2) : null,
                'menge'  => $da[$art] ? round($s['menge'], 2) : null,
                'umwelt' => $s['azStrom'] > 0 ? round($art === 'heizen' ? max(0.0, $s['azMenge'] - $s['azStrom']) : $s['azMenge'], 2) : null,
                'az'     => $s['azStrom'] >= 0.1 ? round($s['azMenge'] / $s['azStrom'], 1) : null,
                'gesamt' => $rund($werte['gesamt'][$art], 1)
            ];
        };
        return [
            'zeitraum' => $plan['zeitraum'],
            'modus'    => $modus,
            'titel'    => $titel . ' je ' . $plan['je'],
            'kurz'     => $plan['kurz'],
            'balken'   => $balken,
            'strom'    => $stromDa ? round($summe['heizen']['strom'] + $summe['kuehlen']['strom'], 2) : null,
            'heizen'   => $teil('heizen'),
            'kuehlen'  => $teil('kuehlen'),
            'technik'  => array_map(static fn ($w) => $w === null ? null : round((float) $w, 2), $werte['technik'])
        ];
    }

    // ---------------------------------------------------------------- Prüfung und Hilfen

    /** @return string[] Hinweise für das Formular */
    private function Pruefen(): array
    {
        $fehler = [];
        if ($this->ReadPropertyFloat('SollMin') >= $this->ReadPropertyFloat('SollMax')) {
            $fehler[] = 'Der kleinste Sollwert muss unter dem größten liegen.';
        }
        $belegt = [];
        foreach ($this->AktiveRaeume() as $i) {
            $platz = $this->ReadPropertyString('Raum' . $i . 'Platz');
            $name = $this->ReadPropertyString('Raum' . $i . 'Name');
            if (isset($belegt[$platz])) {
                $fehler[] = $name . ' und ' . $belegt[$platz] . ' haben dieselbe Position (' . (self::PLAETZE[$platz] ?? $platz) . '). ' . $name . ' steht deshalb auf einem freien Platz.';
            }
            $belegt[$platz] ??= $name;
        }
        if ($this->ReadPropertyBoolean('Testbetrieb')) {
            return $fehler;
        }

        $felder = self::ANLAGEN_VARIABLEN;
        foreach ($this->AktiveRaeume() as $i) {
            foreach (self::RAUM_VARIABLEN as $feld) {
                $felder['Raum' . $i . $feld] = $this->ReadPropertyString('Raum' . $i . 'Name') . ' ' . $feld;
            }
        }

        $benutzt = [];
        foreach ($felder as $eigenschaft => $name) {
            $id = $this->ReadPropertyInteger($eigenschaft);
            // Die Konsole trägt für ein geleertes Feld eine 1 ein
            if ($id <= 1) {
                continue;
            }
            if (!IPS_ObjectExists($id)) {
                $fehler[] = $name . ': Das Objekt ' . $id . ' gibt es nicht mehr.';
                continue;
            }
            if (!IPS_VariableExists($id)) {
                $fehler[] = $name . ': ' . IPS_GetName($id) . ' (' . $id . ') ist keine Variable.';
                continue;
            }
            // Betriebsart und Ein/Aus dürfen sich mehrere Räume teilen, alles andere nicht
            if (isset($benutzt[$id]) && preg_match('/(Modus|Ein)$/', $eigenschaft) !== 1) {
                $fehler[] = $name . ': Die Variable ' . $id . ' ist schon als „' . $benutzt[$id] . '“ eingetragen.';
            }
            $benutzt[$id] = $name;

            if ((preg_match('/^Raum\dSoll$/', $eigenschaft) === 1 || $eigenschaft === 'VarFluester') && !HasAction($id)) {
                $fehler[] = $name . ': Die Variable ' . $id . ' hat keine Aktion und lässt sich nicht bedienen.';
            }
            if (in_array($eigenschaft, ['VarStrom', 'VarWaerme', 'VarKaelte'], true) && !$this->AlsZaehlerGeloggt($id)) {
                $fehler[] = $name . ': Die Variable ' . $id . ' ist nicht als Zähler im Archiv geloggt.';
            }
        }
        return $fehler;
    }

    /** @return int[] */
    /** @return int[] Nummern der angezeigten Räume */
    private function AktiveRaeume(): array
    {
        return array_values(array_filter(array_keys(self::RAEUME), fn (int $i): bool => $this->ReadPropertyBoolean('Raum' . $i . 'Aktiv')));
    }

    /**
     * Platz im Haus je angezeigtem Raum. Ist ein Platz doppelt vergeben, bekommt der spätere Raum
     * einen freien, zuerst auf derselben Etage.
     *
     * @return array<int, string>
     */
    private function Plaetze(): array
    {
        $plaetze = [];
        $offen = [];
        foreach ($this->AktiveRaeume() as $i) {
            $wunsch = $this->ReadPropertyString('Raum' . $i . 'Platz');
            if (isset(self::PLAETZE[$wunsch]) && !in_array($wunsch, $plaetze, true)) {
                $plaetze[$i] = $wunsch;
            } else {
                $offen[$i] = $wunsch;
            }
        }
        foreach ($offen as $i => $wunsch) {
            $frei = array_values(array_diff(array_keys(self::PLAETZE), $plaetze));
            $etage = array_values(array_filter($frei, static fn (string $p): bool => $p[0] === substr($wunsch, 0, 1)));
            $plaetze[$i] = $etage[0] ?? $frei[0];
        }
        ksort($plaetze);
        return $plaetze;
    }

    private function VerknuepfteVariablen(): array
    {
        $ids = [];
        foreach (array_keys(self::ANLAGEN_VARIABLEN) as $feld) {
            $ids[] = $this->ReadPropertyInteger($feld);
        }
        foreach ($this->AktiveRaeume() as $i) {
            foreach (self::RAUM_VARIABLEN as $feld) {
                $ids[] = $this->ReadPropertyInteger('Raum' . $i . $feld);
            }
        }
        return array_values(array_unique(array_filter($ids, fn (int $id): bool => $this->Existiert($id))));
    }

    private function Existiert(int $id): bool
    {
        return $id > 1 && IPS_VariableExists($id);
    }

    private function Zahl(string $eigenschaft): ?float
    {
        $id = $this->ReadPropertyInteger($eigenschaft);
        if (!$this->Existiert($id)) {
            return null;
        }
        $wert = GetValue($id);
        return is_numeric($wert) ? (float) $wert : null;
    }

    private function Schalten(int $id, float|bool $wert, string $name): void
    {
        if (!$this->Existiert($id) || !HasAction($id)) {
            $this->Melden($name . ': Keine bedienbare Variable eingetragen.');
            return;
        }
        $wert = match (IPS_GetVariable($id)['VariableType']) {
            VARIABLETYPE_BOOLEAN => (bool) $wert,
            VARIABLETYPE_INTEGER => (int) round((float) $wert),
            VARIABLETYPE_FLOAT   => (float) $wert,
            default              => (string) $wert
        };
        if (!RequestAction($id, $wert)) {
            $this->Melden($name . ': Schalten der Variable ' . $id . ' ist fehlgeschlagen.');
        }
    }

    /** Schickt den echten Stand auch dann, wenn er unverändert ist, damit die Kachel nie einen falschen Wert behält. */
    private function ErneutSenden(): void
    {
        $this->SetBuffer('Gesendet', '');
        $this->Aktualisieren();
    }

    /** Nur Fehler werden geloggt. Die Ausgabe erscheint zusätzlich in der Visualisierung. */
    private function Melden(string $text): void
    {
        $this->LogMessage($text, KL_ERROR);
        echo $text;
    }
}
