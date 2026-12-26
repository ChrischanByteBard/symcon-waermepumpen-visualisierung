# Wärmepumpenansicht für IP-Symcon

Kachel mit den Ansichten **Haus**, **Ring**, **Räume** und **Auswertung**. Version 0.2.0, ab IP-Symcon 8.1.

Das Modul zeigt vorhandene Variablen an und schaltet Sollwerte und Flüsterbetrieb über deren Aktion. Es spricht nicht selbst mit Shelly, Faikout oder Onecta.

## Installation

**Über GitHub (empfohlen):** Unter *Kern Instanzen > Modules* diese Adresse hinzufügen:

```
https://github.com/ChrischanByteBard/symcon-waermepumpen-visualisierung
```

**Lokal:** Den Inhalt dieses Repositorys als Ordner `symcon-waermepumpen-visualisierung` in den Ordner `modules` von IP-Symcon kopieren und den Symcon-Dienst neu starten.

Danach eine Instanz **Waermepumpenansicht** anlegen und sie in die Kachel-Visualisierung aufnehmen. Große Kacheln zeigen alles, sehr kleine nur Gerät, Status und Außentemperatur.

## Testbetrieb

Nach dem Anlegen ist der Testbetrieb an. Die Kachel zeigt Beispielwerte, und **es wird nichts geschaltet**. Den Status schaltest du über die Knöpfe unten im Formular oder über die Variable *Status* um.

## Variablen eintragen

Alle Felder sind freiwillig. Was fehlt, erscheint als Strich.

| Feld | Quelle | Hinweis |
|---|---|---|
| Wirkleistung | Shelly, 59899 | schon vorhanden |
| Stromzähler | Shelly, 17550 | vorher prüfen, ob der Kanal stimmt; als Zähler loggen |
| Messgerät erreichbar | Shelly, 12642 | bei „Offline“ zeigt die Kachel „Keine Daten“ |
| Außentemperatur | Faikout oder vorhandener Fühler | |
| Verdichter | Faikout, `comp` | geht vor Wirkleistung |
| Raumtemperatur, Soll, Ein, Betriebsart | Faikout je Raum | Soll braucht eine Aktion |
| Wärmemenge | noch offen, eventuell Onecta | in kWh, als Zähler loggen |

Der Schalter *Testbetrieb* muss aus sein, damit echte Werte erscheinen. Fehler wie doppelte Variablen, fehlende Aktionen oder fehlendes Zähler-Logging stehen oben im Formular.

## So entsteht der Status

Der erste zutreffende Punkt gilt:

1. Messgerät nicht erreichbar, Werte veraltet oder weder Verdichter noch Leistung eingetragen: **Keine Daten**
2. Störungsvariable gesetzt: **Störung**
3. Abtauvariable gesetzt: **Taut ab**
4. Verdichter steht oder Leistung unter der Schwelle: **Standby**
5. Ein eingeschaltetes Innengerät heizt: **Heizt**, bei aktivierter Herleitung und kaltem Wärmetauscher **Taut ab**
6. Ein eingeschaltetes Innengerät kühlt: **Kühlt**
7. Betriebsart unbekannt: **Läuft**

Die Werte für Heizen und Kühlen (`H` und `C`) sind einstellbar. Die Herleitung des Abtauens ist aus, bis sie an der Anlage geprüft ist.

Die Variable *Status* lässt sich loggen und weiterverwenden:
0 Keine Daten, 1 Standby, 2 Heizt, 3 Kühlt, 4 Taut ab, 5 Störung, 6 Läuft.

## Arbeitszahl

Wärmemenge heute geteilt durch Strom heute, beides aus dem Archiv und höchstens einmal pro Minute gelesen. Wird an einem Tag geheizt und gekühlt, zeigt die Kachel keine Arbeitszahl, weil sich der Strom nicht aufteilen lässt.

## Auswertung

Erreichbar über *Auswertung* oben neben Haus/Ring, auf dem Handy in der Hausansicht über den Knopf in der Leiste unten und in der Ringansicht über das Balkensymbol. Die Werte werden erst berechnet, wenn der Tab sie anfordert, und höchstens einmal pro Minute neu. Solange er offen ist, frischt er alle 5 Minuten auf.

- **Zeiträume:** Tag (je Stunde), letzte 7 Tage, aktueller Monat und Heizperiode (September bis Mai, je Monat).
- **Kennzahlen:** Strom, Wärme und davon der Anteil aus der Luft, Arbeitszahl des Zeitraums und über alle aufgezeichneten Monate.
- **Diagramm:** Strom unten, Wärme aus der Luft oben, zusammen die gelieferte Wärme. Beim Darüberfahren oder Antippen erscheinen die Werte des Balkens.
- **Technik:** Laufzeit und Starts des Verdichters, Abtauvorgänge, Ø Außentemperatur, höchste Leistung und Stand-by-Leistung.

Woher die Werte kommen:

| Wert | Quelle | Voraussetzung |
|---|---|---|
| Strom, Wärme | Stromzähler, Wärmemenge Heizen | als Zähler geloggt |
| Arbeitszahl | Wärme geteilt durch Strom | nur Abschnitte, in denen ausschließlich geheizt wurde |
| Ø Außentemperatur | Außentemperatur | geloggt (Standard) |
| Höchste Leistung | Höchstwert der Wirkleistung | geloggt (Standard) |
| Stand-by | kleinster Stundenmittelwert der Wirkleistung, höchstens über 31 Tage | geloggt (Standard) |
| Laufzeit, Starts, Abtauvorgänge | eigene Variablen des Moduls | zählen nur im Echtbetrieb |

Für Laufzeit, Starts und Abtauvorgänge legt das Modul drei eigene Variablen an. Beim Ausschalten des Testbetriebs schaltet es für diese drei das Logging als Zähler ein, andere Variablen fasst es nicht an. Gezählt wird ab dann. Fehlen Daten (Status *Keine Daten*), zählt das Modul nichts, damit nach einer Lücke kein falscher Start entsteht; Lücken über 10 Minuten zählen nicht als Laufzeit.

Ohne Wärmezähler zeigt die Auswertung nur Strom und Technik, ohne Arbeitszahl.

## Bedienung

- Mehrere schnelle Tipps auf + oder − werden zu einem Schaltbefehl zusammengefasst.
- Bestätigt die Anlage den Sollwert nicht innerhalb von 8 Sekunden, springt die Anzeige auf den echten Wert zurück.
- Jedes Gerät merkt sich, ob zuletzt Haus oder Ring gewählt war.
- Ins Log kommen nur Fehler.

## Noch nicht enthalten

Kälte in der Auswertung. Gekühlte Abschnitte zählen beim Strom mit, haben aber keine Arbeitszahl.

## Änderungen

**0.2.0**
- Neuer Tab *Auswertung* mit Kennzahlen, Diagramm und Technikwerten für Tag, Woche, Monat und Heizperiode, auch für schmale Kacheln.
- Neue eigene Variablen *Verdichterlaufzeit*, *Verdichterstarts* und *Abtauvorgänge*, im Echtbetrieb als Zähler geloggt.

**0.1.3**
- Behebt das minutenlange Übernehmen: Die Felder sind jetzt allgemeine Objekt-Auswahlfelder. Variablen-Auswahlfelder ließen die Konsole bei jeder Live-Meldung alle Objekte durchsuchen, was den Browser bei vielen Feldern und Meldungen blockiert hat. Ist keine Variable gewählt, weist das Formular darauf hin.
- Verknüpfte Variablen sind wieder als Referenz angemeldet. Symcon zeigt dadurch an, dass die Kachel sie nutzt.

**0.1.2**
- Formular wieder mit aufklappbaren Bereichen wie in 0.1. Zuordnungen aus 0.1 und 0.1.1 bleiben erhalten.
- Das Modul meldet verknüpfte Variablen nicht mehr als Referenz an, um das Übernehmen zu beschleunigen. Symcon zeigt bei den Variablen deshalb nicht an, dass die Kachel sie nutzt.
- Geleerte Auswahlfelder werden nicht mehr als fehlende Variable gemeldet.

**0.1.1**
- Tabelle statt einzelner Auswahlfelder (in 0.1.2 zurückgenommen).
- Das Modul erscheint nur noch einmal in der Instanzauswahl.
