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

        $this->SetBuffer('Energie', '');
        $this->SetBuffer('Gesendet', '');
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
