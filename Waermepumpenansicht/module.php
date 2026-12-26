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

    private const ZEITRAEUME = ['tag', 'woche', 'monat', 'saison'];
    private const ZAEHLER = ['Laufzeit', 'Starts', 'Abtauvorgaenge'];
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

        foreach (['Wohnen', 'Küche', 'Schlafzimmer'] as $i => $name) {
            $this->RegisterPropertyString('Raum' . $i . 'Name', $name);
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
                $this->Aktualisieren();
            }
            return;
        }

        if (preg_match('/^Soll([0-2])$/', $Ident, $treffer) === 1) {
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

        foreach (['oben im Haus', 'unten links', 'unten rechts'] as $i => $lage) {
            $elemente[] = ['type' => 'ExpansionPanel', 'caption' => 'Raum ' . ($i + 1) . ': ' . $this->ReadPropertyString('Raum' . $i . 'Name') . ' (' . $lage . ')', 'items' => [
                ['type' => 'ValidationTextBox', 'name' => 'Raum' . $i . 'Name', 'caption' => 'Name'],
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
            $aktionen[] = ['type' => 'Label', 'caption' => 'Testbetrieb: Status in der Kachel umschalten'];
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
        for ($i = 0; $i < 3; $i++) {
            $sollID = $this->ReadPropertyInteger('Raum' . $i . 'Soll');
            $raeume[] = [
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
        $this->Zaehlen($status);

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
            self::HEIZEN      => [2.5, [21.1, 21.3, 18.1], [21.0, 21.5, 18.0]],
            self::KUEHLEN     => [29.5, [23.6, 24.2, 21.4], [23.5, 24.0, 21.0]],
            self::ABTAUEN     => [0.8, [20.9, 21.2, 18.0], [21.0, 21.5, 18.0]],
            self::STANDBY     => [12.5, [21.6, 21.8, 18.9], [21.0, 21.5, 18.0]],
            self::STOERUNG    => [2.5, [19.4, 19.7, 17.2], [21.0, 21.5, 18.0]],
            self::LAEUFT      => [2.5, [21.1, 21.3, 18.1], [21.0, 21.5, 18.0]],
            self::KEINE_DATEN => [null, [null, null, null], [null, null, null]]
        ];
        $status = $this->GetValue('Status');
        [$aussen, $ist, $soll] = $szenen[$status] ?? $szenen[self::HEIZEN];
        $gemerkt = json_decode($this->ReadAttributeString('TestSoll'), true);

        $raeume = [];
        for ($i = 0; $i < 3; $i++) {
            $raeume[] = [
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
                return 'Alle Räume sind warm genug';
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
        for ($i = 0; $i < 3; $i++) {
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
        $werte = $this->Zusammenfassen($plan, $werte['balken'], $werte['technik'], $werte['jaz'], $werte['waermeDa']);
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
                    'titel' => 'Wärme je Stunde, heute', 'kurz' => 'heute'];
            case 'monat':
                $tage = (int) date('t', $jetzt);
                for ($d = 1; $d <= $tage; $d++) {
                    $balken[] = ['start' => mktime(0, 0, 0, $n, $d, $j), 'l' => in_array($d, [1, 8, 15, 22, 29], true) ? (string) $d : '', 'lang' => $d . '. ' . self::MONATE[$n - 1]];
                }
                return ['zeitraum' => 'monat', 'stufe' => 1, 'format' => 'Ymd', 'balken' => $balken, 'bis' => mktime(0, 0, 0, $n + 1, 1, $j) - 1,
                    'titel' => 'Wärme je Tag, ' . self::MONATE[$n - 1], 'kurz' => self::MONATE[$n - 1]];
            case 'saison':
                $beginn = $n >= 9 ? $j : $j - 1;
                for ($k = 0; $k < 9; $k++) {
                    $monat = ($k + 8) % 12 + 1;
                    $jahr = $monat >= 9 ? $beginn : $beginn + 1;
                    $balken[] = ['start' => mktime(0, 0, 0, $monat, 1, $jahr), 'l' => mb_substr(self::MONATE[$monat - 1], 0, 3), 'lang' => self::MONATE[$monat - 1] . ' ' . $jahr];
                }
                return ['zeitraum' => 'saison', 'stufe' => 3, 'format' => 'Ym', 'balken' => $balken, 'bis' => mktime(0, 0, 0, 6, 1, $beginn + 1) - 1,
                    'titel' => 'Wärme je Monat, Heizperiode ' . $beginn . '/' . substr((string) ($beginn + 1), 2), 'kurz' => 'Heizperiode'];
            default:
                for ($i = 6; $i >= 0; $i--) {
                    $start = mktime(0, 0, 0, $n, $t - $i, $j);
                    $tag = self::TAGE[(int) date('w', $start)];
                    $balken[] = ['start' => $start, 'l' => $tag, 'lang' => $tag . ', ' . date('d.m.', $start)];
                }
                return ['zeitraum' => 'woche', 'stufe' => 1, 'format' => 'Ymd', 'balken' => $balken, 'bis' => mktime(0, 0, 0, $n, $t + 1, $j) - 1,
                    'titel' => 'Wärme je Tag, letzte 7 Tage', 'kurz' => 'letzte 7 Tage'];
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
        $leistung = $this->ReadPropertyInteger('VarLeistung');

        $balken = [];
        foreach ($plan['balken'] as $b) {
            $schluessel = date($plan['format'], $b['start']);
            $vorbei = $b['start'] <= time();
            $balken[] = [
                'l'      => $b['l'],
                'lang'   => $b['lang'],
                'strom'  => $vorbei && $strom !== null ? ($strom[$schluessel] ?? 0.0) : null,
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
            'jaz'      => $this->Gesamtarbeitszahl(),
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

    /** Arbeitszahl über alle aufgezeichneten Monate, in denen nur geheizt wurde. Einmal pro Stunde neu. */
    private function Gesamtarbeitszahl(): ?float
    {
        $puffer = json_decode($this->GetBuffer('Jaz'), true);
        if (is_array($puffer) && time() - $puffer['zeit'] < 3600) {
            return $puffer['wert'];
        }
        $reihe = fn (string $eigenschaft): ?array => $this->Werte($this->ReadPropertyInteger($eigenschaft), 3, 0, time(), 'Avg', 'Ym', true);
        $strom = $reihe('VarStrom');
        $waerme = $reihe('VarWaerme');
        $kaelte = $reihe('VarKaelte') ?? [];
        $wert = null;
        if ($strom !== null && $waerme !== null) {
            $s = 0.0;
            $w = 0.0;
            foreach ($waerme as $monat => $menge) {
                if ($menge > 0 && ($kaelte[$monat] ?? 0) <= 0 && isset($strom[$monat])) {
                    $s += $strom[$monat];
                    $w += $menge;
                }
            }
            $wert = $s >= 1 ? $w / $s : null;
        }
        $this->SetBuffer('Jaz', json_encode(['zeit' => time(), 'wert' => $wert]));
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

    /** Beispielwerte für den Testbetrieb, passend zum Zeitraster. */
    private function Testauswertung(array $plan): array
    {
        $welle = static fn (int $h): float => cos(($h - 4) / 24 * 2 * M_PI);
        $reihen = [
            'tag'    => array_map(static fn (int $h): array => [0.36 + 0.08 * $welle($h), 3.72 - 0.28 * $welle($h), 2.5 - 2.4 * $welle($h)], range(0, 23)),
            'woche'  => [[7.9, 3.8, 3.1], [9.1, 3.6, 1.2], [11.6, 3.1, -2.4], [10.0, 3.4, 0.5], [8.6, 3.7, 2.5], [7.0, 4.0, 4.8], [6.2, 4.2, 6.0]],
            'monat'  => array_map(static function (int $d): array {
                $aussen = 5.5 + 3.2 * sin($d / 3.6) - $d * 0.12;
                return [7.4 + 0.55 * (4 - $aussen), min(4.4, max(2.8, 3.45 + 0.09 * $aussen)), $aussen];
            }, range(1, count($plan['balken']))),
            'saison' => [[40, 4.6, 14.1], [120, 4.1, 10.2], [210, 3.7, 5.6], [290, 3.4, 2.9], [300, 3.3, 1.4], [240, 3.5, 2.6], [170, 3.9, 6.1], [80, 4.3, 9.8], [25, 4.7, 13.7]]
        ];
        $technik = [
            'tag'    => [14.2, 6, 3, 2.5, 1.42, 18],
            'woche'  => [88, 37, 19, 2.2, 1.86, 18],
            'monat'  => [341, 152, 71, 3.4, 2.10, 19],
            'saison' => [2180, 960, 410, 5.1, 2.31, 18]
        ];
        $balken = [];
        foreach ($plan['balken'] as $i => $b) {
            [$strom, $az, $aussen] = $reihen[$plan['zeitraum']][$i];
            $balken[] = ['l' => $b['l'], 'lang' => $b['lang'], 'strom' => $strom, 'waerme' => $strom * $az, 'kaelte' => 0.0, 'aussen' => $aussen];
        }
        $saison = $reihen['saison'];
        $t = $technik[$plan['zeitraum']];
        return [
            'balken'   => $balken,
            'waermeDa' => true,
            'jaz'      => array_sum(array_map(static fn (array $r): float => $r[0] * $r[1], $saison)) / array_sum(array_column($saison, 0)),
            'technik'  => ['lauf' => $t[0], 'starts' => $t[1], 'abtau' => $t[2], 'aussen' => $t[3], 'spitze' => $t[4], 'standby' => $t[5]]
        ];
    }

    /** Rechnet Summen und Arbeitszahlen. Nur Abschnitte, in denen ausschließlich geheizt wurde, ergeben eine Arbeitszahl. */
    private function Zusammenfassen(array $plan, array $balken, array $technik, ?float $jaz, bool $waermeDa): array
    {
        $rund = static fn (?float $w, int $stellen = 2): ?float => $w === null ? null : round($w, $stellen);
        $strom = 0.0;
        $waerme = 0.0;
        $heizStrom = 0.0;
        $heizWaerme = 0.0;
        $stromDa = false;
        foreach ($balken as &$b) {
            $b['az'] = null;
            if ($b['strom'] !== null) {
                $stromDa = true;
                $strom += $b['strom'];
            }
            if ($b['waerme'] !== null) {
                $waerme += $b['waerme'];
            }
            if ($b['strom'] !== null && $b['waerme'] !== null && $b['waerme'] > 0 && $b['strom'] >= 0.05 && !($b['kaelte'] > 0)) {
                $b['az'] = round($b['waerme'] / $b['strom'], 1);
                $heizStrom += $b['strom'];
                $heizWaerme += $b['waerme'];
            }
            // Nur geheizte Abschnitte zeigen den Anteil aus der Luft
            $b['luft'] = $b['az'] === null ? 0.0 : round(max(0, $b['waerme'] - $b['strom']), 3);
            $b['strom'] = $rund($b['strom'], 3);
            $b['waerme'] = $rund($b['waerme'], 3);
            $b['aussen'] = $rund($b['aussen'], 1);
            unset($b['kaelte']);
        }
        unset($b);
        return [
            'zeitraum' => $plan['zeitraum'],
            'titel'    => $waermeDa ? $plan['titel'] : str_replace('Wärme je', 'Strom je', $plan['titel']),
            'kurz'     => $plan['kurz'],
            'balken'   => $balken,
            'strom'    => $stromDa ? $rund($strom) : null,
            'waerme'   => $waermeDa ? $rund($waerme) : null,
            'luft'     => $heizStrom > 0 ? $rund(max(0, $heizWaerme - $heizStrom)) : null,
            'az'       => $heizStrom >= 0.1 ? $rund($heizWaerme / $heizStrom, 1) : null,
            'jaz'      => $rund($jaz, 1),
            'technik'  => array_map(static fn ($w) => $w === null ? null : round((float) $w, 2), $technik)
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
        if ($this->ReadPropertyBoolean('Testbetrieb')) {
            return $fehler;
        }

        $felder = self::ANLAGEN_VARIABLEN;
        for ($i = 0; $i < 3; $i++) {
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
    private function VerknuepfteVariablen(): array
    {
        $ids = [];
        foreach (array_keys(self::ANLAGEN_VARIABLEN) as $feld) {
            $ids[] = $this->ReadPropertyInteger($feld);
        }
        for ($i = 0; $i < 3; $i++) {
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
