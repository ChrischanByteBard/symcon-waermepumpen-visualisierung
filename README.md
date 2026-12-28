# Wärmepumpenansicht für IP-Symcon

Kachel mit den Ansichten **Haus**, **Ring**, **Räume** und **Auswertung**. Version 0.4.0, ab IP-Symcon 8.1.

Das Modul zeigt vorhandene Variablen an und schaltet Sollwerte und Flüsterbetrieb über deren Aktion. Es spricht nicht selbst mit Shelly, Faikout oder Onecta.

## Installation

**Über GitHub (empfohlen):** Unter *Kern Instanzen > Modules* diese Adresse hinzufügen:

```
https://github.com/ChrischanByteBard/symcon-waermepumpen-visualisierung
```

**Lokal:** Den Inhalt dieses Repositorys als Ordner `symcon-waermepumpen-visualisierung` in den Ordner `modules` von IP-Symcon kopieren und den Symcon-Dienst neu starten.

Danach eine Instanz **Waermepumpenansicht** anlegen und sie in die Kachel-Visualisierung aufnehmen. Große Kacheln zeigen alles, sehr kleine nur Gerät, Status und Außentemperatur.

## Testbetrieb

Nach dem Anlegen ist der Testbetrieb an. Die Kachel zeigt Beispielwerte, und **es wird nichts geschaltet**. Den Status schaltest du über die Knöpfe unten im Formular oder über die Variable *Status* um. Bei *Kühlt* zeigt auch die Auswertung für Tag, Woche und Monat Sommerwerte, das Jahr enthält immer beides.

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
| Wärmemenge Heizen, Wärmemenge Kühlen | noch offen, eventuell Onecta | in kWh, als Zähler loggen |

Der Schalter *Testbetrieb* muss aus sein, damit echte Werte erscheinen. Fehler wie doppelte Variablen, fehlende Aktionen oder fehlendes Zähler-Logging stehen oben im Formular.

## Räume

Bis zu vier Innengeräte lassen sich anzeigen. Je Raum gibt es im Formular:

- **Raum anzeigen:** Abgeschaltete Räume verschwinden aus allen Ansichten und zählen nicht für den Status. Ihre Einstellungen bleiben gespeichert.
- **Position im Haus:** oben oder unten, jeweils links oder rechts. Ist ein Raum auf seiner Etage allein, füllt er sie ganz aus. Eine Etage ohne Raum bleibt grau.

Haben zwei Räume dieselbe Position, zeigt die Kachel den zweiten auf einem freien Platz, und das Formular weist darauf hin. Voreingestellt sind drei Räume, der vierte ist aus.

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

Wärmemenge heute geteilt durch Strom heute, beides aus dem Archiv und höchstens einmal pro Minute gelesen. Wird an einem Tag geheizt und gekühlt, zeigt die Kachel keine Arbeitszahl, dafür die Auswertung beide getrennt.

## Auswertung

Erreichbar in der Hausansicht über den Knopf *Auswertung* unten rechts, in der Ringansicht über das Balkensymbol neben dem Umschalter. Die Werte werden erst berechnet, wenn der Tab sie anfordert, und höchstens einmal pro Minute neu. Solange er offen ist, frischt er alle 5 Minuten auf.

- **Zeiträume:** Tag (je Stunde), letzte 7 Tage, aktueller Monat und letzte 12 Monate.
- **Kennzahlen:** Strom, Wärme oder Kälte und Arbeitszahl. Wurde im Zeitraum geheizt und gekühlt, stehen beide Werte nebeneinander.
- **Diagramm:** An der Nulllinie der Strom, außen die Wärme aus der Luft (Heizen) oder aus dem Haus (Kühlen). Kommt beides vor, zeigt Heizen nach oben und Kühlen nach unten. Beim Darüberfahren oder Antippen erscheinen die Werte des Balkens.
- **Technik:** Laufzeit und Starts des Verdichters, Abtauvorgänge, Ø Außentemperatur, höchste Leistung und Stand-by-Leistung.

Woher die Werte kommen:

| Wert | Quelle | Voraussetzung |
|---|---|---|
| Strom, Wärme, Kälte | Stromzähler, Wärmemenge Heizen, Wärmemenge Kühlen | als Zähler geloggt |
| Strom Kühlen | eigene Variable des Moduls | Stromzähler und Betriebsart der Räume eingetragen, zählt nur im Echtbetrieb |
| Strom Heizen | Stromzähler minus Strom Kühlen | |
| Arbeitszahl | Wärme oder Kälte geteilt durch den zugehörigen Strom | nur Abschnitte, für die beide Werte vorliegen |
| Ø Außentemperatur | Außentemperatur | geloggt (Standard) |
| Höchste Leistung | Höchstwert der Wirkleistung | geloggt (Standard) |
| Stand-by | kleinster Stundenmittelwert der Wirkleistung, höchstens über 31 Tage | geloggt (Standard) |
| Laufzeit, Starts, Abtauvorgänge | eigene Variablen des Moduls | zählen nur im Echtbetrieb |

Für Laufzeit, Starts, Abtauvorgänge und Strom Kühlen legt das Modul vier eigene Variablen an. Beim Ausschalten des Testbetriebs schaltet es für diese vier das Logging als Zähler ein, andere Variablen fasst es nicht an. Gezählt wird ab dann. Fehlen Daten (Status *Keine Daten*), zählt das Modul nichts, damit nach einer Lücke kein falscher Start entsteht; Lücken über 10 Minuten zählen nicht als Laufzeit.

Stand-by-Strom zählt zu der Betriebsart, die zuletzt lief. Im Sommer gehört er also zum Kühlen, sobald einmal gekühlt wurde. Fehlt die Betriebsart, zählt aller Strom zum Heizen.

Ohne Wärme- und Kältezähler zeigt die Auswertung nur Strom und Technik, den Strom aber weiterhin getrennt nach Heizen und Kühlen.

## Bedienung

- Mehrere schnelle Tipps auf + oder − werden zu einem Schaltbefehl zusammengefasst.
- Bestätigt die Anlage den Sollwert nicht innerhalb von 8 Sekunden, springt die Anzeige auf den echten Wert zurück.
- Jedes Gerät merkt sich, ob zuletzt Haus oder Ring gewählt war.
- Ins Log kommen nur Fehler.

## Änderungen

**0.4.0**
- Bis zu vier Räume, einzeln abschaltbar und mit wählbarer Position im Haus. Bestehende Einrichtungen bleiben unverändert.
- Die Ringansicht zeigt auf allen Geräten das Balkensymbol für die Auswertung.

**0.3.1**
- Die Überschrift erscheint jetzt auch auf dem Handy, in der Haus- und in der Ringansicht. Nur in sehr flachen Kacheln entfällt sie.
- Der Knopf *Auswertung* sitzt in der Hausansicht auch in breiten Kacheln unten im dunklen Banner.

**0.3.0**
- Auswertung auch für das Kühlen: Strom, Kälte und Arbeitszahl getrennt vom Heizen.
- Neue eigene Variable *Strom Kühlen*, im Echtbetrieb als Zähler geloggt. Sie braucht keine Daten von Daikin.
- *Jahr* (letzte 12 Monate) ersetzt *Heizperiode*, damit der Sommer enthalten ist.
- Tage und Monate, an denen geheizt und gekühlt wurde, haben jetzt getrennte Arbeitszahlen.
- Zähler können nicht mehr doppelt zählen, wenn Timer und Variablenmeldung gleichzeitig kommen.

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
