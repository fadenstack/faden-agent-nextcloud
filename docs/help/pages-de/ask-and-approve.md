# Fragen und freigeben {#ask-and-approve}

Nehmen Sie eine Datei oder einen Ordner auf, fragen Sie in Ihren eigenen Worten und prüfen Sie jede Änderung, bevor
der Agent sie vornimmt. Keine Datei wird erstellt oder geändert, bis Sie **Zulassen** wählen, und Sie können
den Agenten jederzeit stoppen.

![Das Panel: eine Frage zum aufgenommenen Vertrag, die Antwort mit der zitierten Textstelle und ihrer Quelle und der Datei-Chip über dem Nachrichtenfeld](images/ask/panel.png)

## Eine Datei oder einen Ordner aufnehmen {#include-a-file-or-folder}

Der Agent liest nur, was Sie ihm geben, und was seine Tools in Ihren Dateien finden, wenn Sie fragen.

1. Wählen Sie unter Dateien eine Datei oder einen Ordner aus (Kästchen anhaken) oder öffnen Sie sein Menü
   **Aktionen** und wählen Sie **Fadenstack fragen**.
2. Die Datei erscheint als Chip über dem Nachrichtenfeld, daneben steht **Nächste Nachricht**.

Gelesen wird sie erst, wenn Sie Ihre Nachricht senden. Um sie wegzulassen, wählen Sie den Chip: Dann steht dort
**Nicht enthalten**. Während eine Antwort geschrieben wird, steht in der Zeile **Diese Antwort**: Wählen Sie dann eine
andere Datei, bereitet das Ihre nächste Nachricht vor und ändert die laufende Antwort nicht.

??? info "Mehr zum Aufnehmen von Dateien"
    - Eine Datei oder ein Ordner pro Nachricht.
    - Der Agent liest die gespeicherte Datei, nicht das, was in einem Editor geöffnet und ungespeichert ist.
      Speichern Sie Ihre Änderungen zuerst.
    - Eine Suchergebniskarte hat **In Nextcloud öffnen**, um die Datei anzusehen, und **Als Kontext hinzufügen**, um
      sie aufzunehmen.
    - Was an den Server Ihrer Organisation geht, wenn Sie eine Datei aufnehmen: siehe
      [Ihre Daten](your-data.md).

## Fragen {#ask}

Tippen Sie Ihre Frage und wählen Sie **Senden**. Zum Beispiel:

- „Suche den neuesten Lieferantenvertrag.“
- „Suche alle PDFs im Ordner Engineering.“
- „Wie lang ist die Kündigungsfrist in diesem Vertrag?“
- „Schreibe eine Zusammenfassung dieses Dokuments als Markdown-Datei im selben Ordner.“

Der Agent findet und liest Dateien selbstständig: Diese Tools lesen nur und brauchen keine Freigabe. Beruht eine
Antwort auf einem Dokument, zeigt sie die Textstelle mit Seite oder Zeile und einen Link darauf. Prüfen Sie die
Textstellen bei allem, was wichtig ist.

## Eine Änderung freigeben {#approve-a-change}

Will der Agent eine Datei erstellen oder ändern, zeigt er zuerst eine Freigabekarte.

![Die Freigabekarte Datei erstellen: der Pfad im Ordner Projects, der vorgeschlagene Inhalt mit seinem Front Matter am Anfang, Zulassen und Ablehnen](images/ask/card.png)

1. Lesen Sie die Karte: **Datei erstellen** oder **Datei ersetzen**, wohin sie kommt, und den ganzen Text unter
   **Vorgeschlagener Inhalt**. Bei einem Ersetzen zeigt **Aktueller Inhalt**, was jetzt dort steht.
2. Wählen Sie **Zulassen**, um genau diesen Text zu speichern, oder **Ablehnen**, um nichts zu speichern.

Nach **Zulassen** steht im Chat **Gespeichert:** und der Name der Datei, mit einer Zeile zu ihrer
KI-Kennzeichnung (siehe [KI-Kennzeichnung](ai-marks.md)).

??? info "Mehr zu den Freigaben"
    - Jede Änderung fragt nach, eine nach der anderen. In diesem Agenten gibt es für Änderungen kein „für diesen
      Chat erlauben“ und kein „immer erlauben“.
    - Eine neue Datei kommt in den Ordner, den Sie aufgenommen haben, oder in den Ordner der Datei, die Sie
      aufgenommen haben. Erstellen überschreibt nie eine Datei, die es schon gibt. Ersetzen klappt nur, wenn sich die Datei seit dem
      Lesen durch den Agenten nicht geändert hat.
    - Eine Karte, die zu lange wartet, läuft ab; es wird nichts gespeichert. Fragen Sie erneut nach einer neuen
      Karte.
    - Ist eine Datei mit ungespeicherten Änderungen in einem Editor geöffnet, lässt Nextcloud Ihren Editor, wie er
      ist: Speichern oder verwerfen Sie Ihre Änderungen und aktualisieren Sie dann die Ansicht.

## Der Tool-Modus {#the-tool-mode}

Der Tool-Modus in der Kopfzeile des Panels legt fest, was der Agent ohne Nachfrage tun darf. Welche Modi Sie wählen
können, entscheidet Ihre Organisation.

| Modus | Was der Agent tut |
|---|---|
| **Aus** | Keine Tools: Der Agent antwortet nur |
| **Nur lesen** | Nur Tools, die nichts ändern |
| **Nachfragen** | Dateiaktionen einzeln freigeben (der übliche Modus) |
| **Automatisch** | Führt Lese-Tools aus; Dateiaktionen benötigen weiterhin Ihre einzelne Freigabe |

In diesem Agenten fragt jede Änderung an einer Datei nach Ihrer Freigabe, in jedem Modus. Mehr unter
[Tools im Chat](../../use/tools.md).

## Stoppen {#stop}

- **Stoppen** im Nachrichtenfeld oder die Escape-Taste stoppt die Antwort, die gerade geschrieben wird. Auch das
  Schließen des Panels stoppt sie.
- Während der Agent arbeitet, zeigt eine Leiste **Assistent arbeitet…** mit **Chat ausblenden** und **Stoppen**.
  **Chat anzeigen** holt den Chat zurück.

Eine Änderung, die Sie schon erlaubt haben, kann gespeichert worden sein, bevor Sie gestoppt haben: Sehen Sie sich
die Datei an.

## Alles stoppen {#stop-everything}

**Alles stoppen** ist die Schaltfläche mit dem Quadrat in der Kopfzeile des Panels. Ein Klick, ohne vorherige Rückfrage:

- stoppt jede Antwort, die gerade geschrieben wird,
- stoppt eine Nachricht, die Sie gesendet haben, die aber noch nicht hinausgegangen ist, und legt ihren Text zurück
  in das Nachrichtenfeld,
- bricht jede Änderung ab, die auf Ihre Freigabe wartet, sodass nichts davon gespeichert wird,
- beendet jede zeitlich begrenzte Berechtigung, die der Agent auf dem Server Ihrer Organisation hat.

![Die Kopfzeile des Panels nach Alles stoppen: die Zeile unter der Schaltfläche, dass ein Chat gestoppt wurde](images/ask/stop-everything.png)

Eine kurze Zeile unter der Schaltfläche sagt, was gestoppt wurde. Wurde nur eine solche Nachricht gestoppt, sagt die
Zeile, dass nichts lief. Nutzen Sie Alles stoppen, wenn der Agent etwas tut, worum Sie nicht gebeten haben.

## Eine Änderung rückgängig machen {#undo}

Die Schaltfläche **Aktionen des Agenten** in der Kopfzeile listet auf, was der Agent geändert hat. Mit einem eigenen KI-Dienst erscheint sie nicht. Mit einem Fadenstack-Server erscheint sie, wenn Ihr Administrator mindestens eines davon eingeschaltet hat:

- den Verlauf des Agenten,
- Kalender, Aufgaben, Kontakte, E-Mail, Talk, Notizen, Deck, Lesezeichen, Formulare, Tabellen oder Kollektive,
- **Experimentell: Entwicklungsmodus**.

Ist der Verlauf eingeschaltet, bietet sie bei der Aktualisierung einer Textdatei **Dateiänderung rückgängig machen** und **Dateiänderung wiederholen** an. Jedes Rückgängigmachen oder Wiederholen zeigt eine eigene Karte und braucht **Zulassen**.
Sie listet auch die Änderungen des Agenten in Kalender, Aufgaben, Kontakte, E-Mail und Talk. Diese lassen sich nicht
rückgängig machen: Ändern Sie sie in der App selbst zurück. In Notizen, Deck, Lesezeichen, Formulare, Tabellen und
Kollektive ändert der Agent nichts, deshalb zeigt die Liste dazu nichts.

![Aktionen des Agenten: ein Termin im Kalender, eine Nachricht in Talk und ein Entwurf in E-Mail, jeweils nur protokolliert, mit Ergebnis prüfen](images/apps/agent-actions.png)

??? info "Mehr zum Rückgängigmachen"
    - Rückgängigmachen klappt bis zu 7 Tage nach der Änderung und nur, solange niemand die Datei seither bearbeitet
      hat.
    - Ist das Ergebnis einer Änderung unklar, bietet der Eintrag **Ergebnis prüfen** an: Er vergleicht die Datei mit
      dem, was beabsichtigt war, und hält fest, was er findet, ohne die Datei zu ändern.
    - Ohne den Verlauf des Agenten nutzen Sie die Dateiversionen von Nextcloud (**Versionen** in den Details der
      Datei).
