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

    private const RAUM_VARIABLEN = [
        'Ist'      => 'Raumtemperatur',
        'Soll'     => 'Solltemperatur (mit Aktion)',
        'Ein'      => 'Innengerät eingeschaltet',
        'Modus'    => 'Betriebsart',
        'Tauscher' => 'Wärmetauscher (Faikout: liquid)'
    ];

    private const ANLAGEN_VARIABLEN = [
        'VarAussen'     => ['Außengerät', 'Außentemperatur'],
        'VarLeistung'   => ['Außengerät', 'Wirkleistung in W'],
        'VarVerdichter' => ['Außengerät', 'Verdichter (Faikout: comp)'],
        'VarErreichbar' => ['Außengerät', 'Messgerät erreichbar'],
        'VarStoerung'   => ['Außengerät', 'Störung'],
        'VarAbtauen'    => ['Außengerät', 'Abtauen (falls vorhanden)'],
        'VarFluester'   => ['Außengerät', 'Flüsterbetrieb (mit Aktion)'],
        'VarStrom'      => ['Energie', 'Stromzähler (als Zähler geloggt)'],
        'VarWaerme'     => ['Energie', 'Wärmemenge Heizen (als Zähler geloggt)'],
        'VarKaelte'     => ['Energie', 'Wärmemenge Kühlen (als Zähler geloggt)']
    ];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyBoolean('Testbetrieb', true);
        $this->RegisterPropertyBoolean('Ueberschrift', true);
        $this->RegisterPropertyString('Startansicht', 'haus');

        foreach (['Wohnen', 'Küche', 'Schlafzimmer'] as $i => $name) {
            $this->RegisterPropertyString('Raum' . $i . 'Name', $name);
            foreach (array_keys(self::RAUM_VARIABLEN) as $feld) {
                $this->RegisterPropertyInteger('Raum' . $i . $feld, 0);
            }
        }
        foreach (array_keys(self::ANLAGEN_VARIABLEN) as $feld) {
            $this->RegisterPropertyInteger($feld, 0);
        }

        // Zuordnung aller Variablen als Liste. Die einzelnen Eigenschaften darüber stammen aus Version 0.1 und
        // gelten nur, solange die Liste für das jeweilige Feld noch keinen Eintrag hat.
        $this->RegisterPropertyString('Zuordnung', '[]');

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
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $optionen = [];
        foreach (self::STATUS as $wert => $s) {
            $optionen[] = ['Value' => $wert, 'Caption' => $s['name'], 'IconActive' => false, 'IconValue' => '', 'Color' => $s['farbe']];
        }
        $this->RegisterVariableInteger('Status', 'Status', [
            'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
            'ICON'         => 'temperature-half',
            'OPTIONS'      => json_encode($optionen)
        ], 0);

        foreach ($this->GetMessageList() as $sender => $nachrichten) {
            foreach ($nachrichten as $nachricht) {
                $this->UnregisterMessage($sender, $nachricht);
            }
        }
        foreach ($this->GetReferenceList() as $id) {
            $this->UnregisterReference($id);
        }

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            return;
        }

        $test = $this->ReadPropertyBoolean('Testbetrieb');
        foreach ($this->VerknuepfteVariablen() as $id) {
            $this->RegisterReference($id);
            if (!$test) {
                $this->RegisterMessage($id, VM_UPDATE);
            }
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
                $this->Schalten($this->VariableID('Raum' . $raum . 'Soll'), $wert, 'Sollwert ' . $this->ReadPropertyString('Raum' . $raum . 'Name'));
            }
            $this->ErneutSenden();
            return;
        }

        if ($Ident === 'Fluester') {
            if ($test) {
                $this->WriteAttributeBoolean('TestFluester', (bool) $Value);
            } else {
                $this->Schalten($this->VariableID('VarFluester'), (bool) $Value, 'Flüsterbetrieb');
            }
            $this->ErneutSenden();
        }
    }

    public function GetConfigurationForm(): string
    {
        $test = $this->ReadPropertyBoolean('Testbetrieb');
        $zahl = static fn (string $name, string $text, string $einheit, int $stellen = 1): array => ['type' => 'NumberSpinner', 'name' => $name, 'caption' => $text, 'suffix' => $einheit, 'digits' => $stellen];
        $fehler = $this->Pruefen();

        $elemente = [];
        foreach ($fehler as [, $text]) {
            $elemente[] = ['type' => 'Label', 'caption' => 'Bitte prüfen: ' . $text, 'bold' => true, 'color' => 0xC8322B];
        }
        $elemente[] = ['type' => 'CheckBox', 'name' => 'Testbetrieb', 'caption' => 'Testbetrieb mit Beispielwerten (es wird nichts geschaltet)'];
        $elemente[] = ['type' => 'Select', 'name' => 'Startansicht', 'caption' => 'Startansicht', 'options' => [
            ['caption' => 'Haus', 'value' => 'haus'],
            ['caption' => 'Ring', 'value' => 'ring']
        ]];
        $elemente[] = ['type' => 'CheckBox', 'name' => 'Ueberschrift', 'caption' => 'Überschrift „Wärmepumpe“ in der Kachel anzeigen'];
        $elemente[] = ['type' => 'RowLayout', 'items' => [
            ['type' => 'ValidationTextBox', 'name' => 'Raum0Name', 'caption' => 'Raum oben'],
            ['type' => 'ValidationTextBox', 'name' => 'Raum1Name', 'caption' => 'Raum unten links'],
            ['type' => 'ValidationTextBox', 'name' => 'Raum2Name', 'caption' => 'Raum unten rechts']
        ]];

        // Eine Liste statt vieler einzelner Auswahlfelder: Die Konsole lädt so immer nur eine Variablenauswahl
        $fehlerFelder = array_column($fehler, 0);
        $zeilen = [];
        foreach ($this->Felder() as $feld => [$bereich, $name]) {
            $zeilen[] = [
                'Feld'     => $feld,
                'Bereich'  => $bereich,
                'Wert'     => $name,
                'Variable' => $this->VariableID($feld),
                'rowColor' => in_array($feld, $fehlerFelder, true) ? '#FFC0C0' : ''
            ];
        }
        $elemente[] = [
            'type'                        => 'List',
            'name'                        => 'Zuordnung',
            'caption'                     => 'Variablen (Zeile bearbeiten, um eine Variable auszuwählen)',
            'add'                         => false,
            'delete'                      => false,
            'rowCount'                    => count($zeilen),
            'loadValuesFromConfiguration' => false,
            'columns'                     => [
                ['caption' => 'Feld', 'name' => 'Feld', 'width' => '0px', 'visible' => false, 'save' => true],
                ['caption' => 'Bereich', 'name' => 'Bereich', 'width' => '160px'],
                ['caption' => 'Wert', 'name' => 'Wert', 'width' => '340px'],
                ['caption' => 'Variable', 'name' => 'Variable', 'width' => 'auto', 'edit' => ['type' => 'SelectVariable']]
            ],
            'values' => $zeilen
        ];

        $elemente[] = ['type' => 'ExpansionPanel', 'caption' => 'Weitere Einstellungen', 'items' => [
            $zahl('LeistungSchwelle', 'Läuft ab (ohne Verdichterwert)', ' W', 0),
            $zahl('MaxAlter', 'Werte gelten als veraltet nach (0 = nie)', ' min', 0),
            ['type' => 'RowLayout', 'items' => [
                ['type' => 'ValidationTextBox', 'name' => 'WertHeizen', 'caption' => 'Betriebsart: Wert für Heizen'],
                ['type' => 'ValidationTextBox', 'name' => 'WertKuehlen', 'caption' => 'Betriebsart: Wert für Kühlen']
            ]],
            ['type' => 'CheckBox', 'name' => 'AbtauenHerleiten', 'caption' => 'Abtauen herleiten: Heizbetrieb, Verdichter läuft, Wärmetauscher im Raum wird kalt'],
            $zahl('AbtauenGrenze', 'Wärmetauscher gilt als kalt unter', ' °C'),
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
            $sollID = $this->VariableID('Raum' . $i . 'Soll');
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

        $fluesterID = $this->VariableID('VarFluester');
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
        $erreichbar = $this->VariableID('VarErreichbar');
        if ($this->Existiert($erreichbar) && !GetValue($erreichbar)) {
            return self::KEINE_DATEN;
        }

        $verdichter = $this->VariableID('VarVerdichter');
        $leistung = $this->VariableID('VarLeistung');
        $quelle = $this->Existiert($verdichter) ? $verdichter : $leistung;
        if (!$this->Existiert($quelle)) {
            return self::KEINE_DATEN;
        }
        $maxAlter = $this->ReadPropertyInteger('MaxAlter');
        if ($maxAlter > 0 && time() - IPS_GetVariable($quelle)['VariableUpdated'] > $maxAlter * 60) {
            return self::KEINE_DATEN;
        }

        $stoerung = $this->VariableID('VarStoerung');
        if ($this->Existiert($stoerung) && !in_array(GetValue($stoerung), [false, 0, 0.0, '', '0'], true)) {
            return self::STOERUNG;
        }

        $abtauen = $this->VariableID('VarAbtauen');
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
            $ein = $this->VariableID('Raum' . $i . 'Ein');
            $modus = $this->VariableID('Raum' . $i . 'Modus');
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
        $id = $this->VariableID($eigenschaft);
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

    /** @return array<string, array{0: string, 1: string}> Feld => [Bereich, Bezeichnung] */
    private function Felder(): array
    {
        $felder = [];
        for ($i = 0; $i < 3; $i++) {
            foreach (self::RAUM_VARIABLEN as $feld => $name) {
                $felder['Raum' . $i . $feld] = [$this->ReadPropertyString('Raum' . $i . 'Name'), $name];
            }
        }
        return $felder + self::ANLAGEN_VARIABLEN;
    }

    private function VariableID(string $feld): int
    {
        foreach (json_decode($this->ReadPropertyString('Zuordnung'), true) ?? [] as $zeile) {
            if (($zeile['Feld'] ?? '') === $feld) {
                return (int) ($zeile['Variable'] ?? 0);
            }
        }
        return $this->ReadPropertyInteger($feld);
    }

    /** @return array<int, array{0: string, 1: string}> [Feld, Hinweis] */
    private function Pruefen(): array
    {
        $fehler = [];
        if ($this->ReadPropertyFloat('SollMin') >= $this->ReadPropertyFloat('SollMax')) {
            $fehler[] = ['SollMin', 'Der kleinste Sollwert muss unter dem größten liegen.'];
        }
        if ($this->ReadPropertyBoolean('Testbetrieb')) {
            return $fehler;
        }

        $benutzt = [];
        foreach ($this->Felder() as $feld => [$bereich, $bezeichnung]) {
            $id = $this->VariableID($feld);
            $name = $bereich . ', ' . $bezeichnung;
            if ($id === 0) {
                continue;
            }
            if (!$this->Existiert($id)) {
                $fehler[] = [$feld, $name . ': Die Variable ' . $id . ' gibt es nicht mehr.'];
                continue;
            }
            // Betriebsart und Ein/Aus dürfen sich mehrere Räume teilen, alles andere nicht
            if (isset($benutzt[$id]) && preg_match('/(Modus|Ein)$/', $feld) !== 1) {
                $fehler[] = [$feld, $name . ': Die Variable ' . $id . ' ist schon bei „' . $benutzt[$id] . '“ eingetragen.'];
            }
            $benutzt[$id] = $name;

            if ((preg_match('/^Raum\dSoll$/', $feld) === 1 || $feld === 'VarFluester') && !HasAction($id)) {
                $fehler[] = [$feld, $name . ': Die Variable ' . $id . ' hat keine Aktion und lässt sich nicht bedienen.'];
            }
            if (in_array($feld, ['VarStrom', 'VarWaerme', 'VarKaelte'], true) && !$this->AlsZaehlerGeloggt($id)) {
                $fehler[] = [$feld, $name . ': Die Variable ' . $id . ' ist nicht als Zähler im Archiv geloggt.'];
            }
        }
        return $fehler;
    }

    /** @return int[] */
    private function VerknuepfteVariablen(): array
    {
        $ids = array_map(fn (string $feld): int => $this->VariableID($feld), array_keys($this->Felder()));
        return array_values(array_unique(array_filter($ids, fn (int $id): bool => $this->Existiert($id))));
    }

    private function Existiert(int $id): bool
    {
        return $id > 0 && IPS_VariableExists($id);
    }

    private function Zahl(string $eigenschaft): ?float
    {
        $id = $this->VariableID($eigenschaft);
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
