# Was er kann {#what-it-can-do}

Der Agent arbeitet in Ihren Nextcloud-Dateien. Er findet und liest Dateien, beantwortet Fragen dazu und erstellt
oder aktualisiert Textdateien, nachdem Sie jede Änderung erlaubt haben. Hat Ihr Administrator sie eingeschaltet,
arbeitet er auch in Kalender, Aufgaben, Kontakte, E-Mail und Talk und liest in Notizen, Deck, Lesezeichen, Formulare,
Tabellen und Kollektive. Diese Seite listet seine Tools und seine Grenzen auf.

Mit einem eigenen KI-Dienst liest der Agent nur. Siehe die Tabelle in [Eine eigene KI](own-ai.md#the-agent-only-reads).

## Seine Tools {#its-tools}

| Der Agent kann | Fragt vorher nach |
|---|---|
| Dateien und Ordner nach Name, Typ, Ordner oder Datum finden | Nein |
| Die Details einer gefundenen Datei oder der aufgenommenen Datei zeigen | Nein |
| Auflisten, was im aufgenommenen Ordner liegt | Nein |
| Die aufgenommene Datei oder eine gefundene Datei lesen | Nein |
| Textstellen in einem Dokument finden, mit Seite oder Zeile | Nein |
| Dateien nach ihrem Inhalt finden, wo Nextcloud einen Volltextindex hat | Nein |
| Eine `.md`- oder `.txt`-Datei erstellen | **Ja, jedes Mal** |
| Den Text einer `.md`- oder `.txt`-Datei ersetzen | **Ja, jedes Mal** |

Tools, die nur lesen, laufen ohne Karte. Jede Änderung zeigt ihre eigene Karte mit dem ganzen Text: siehe
[Fragen und freigeben](ask-and-approve.md).

Ihr Nextcloud-Administrator kann außerdem mit dem Nextcloud-Befehl `occ` einschalten:

- Verlauf (`history_enabled`): Aktualisierungen einer Textdatei durch den Agenten rückgängig machen und wiederholen, jeweils mit
  eigener Freigabe (siehe [Eine Änderung rückgängig machen](ask-and-approve.md#undo)).
- Ordnerübersicht und Freigaben (`files_reads_enabled`): den Baum eines Ordners auflisten und zeigen, mit wem eine Datei geteilt ist.

## In weiteren Nextcloud-Apps {#other-apps}

Hat Ihr Administrator sie eingeschaltet, arbeitet der Agent auch in Kalender, Aufgaben, Kontakte, E-Mail und Talk. Er
arbeitet nur in den Kalendern, Adressbüchern, E-Mail-Konten und Unterhaltungen, die Ihr Administrator benannt hat, und
nur in Ihren eigenen.

| Der Agent kann | Fragt vorher nach |
|---|---|
| Ihre Kalender auflisten und die Termine eines Zeitraums lesen (ohne Angabe von einer Woche zurück bis zwei Monate voraus) | Nein |
| Einen Termin ohne Teilnehmende anlegen, ändern oder löschen | **Ja, jedes Mal** |
| Ihre offenen Aufgaben lesen (auf Wunsch auch erledigte) | Nein |
| Eine Aufgabe anlegen, ändern, erledigen oder löschen | **Ja, jedes Mal** |
| Ihre Adressbücher auflisten und Kontakte lesen oder finden | Nein |
| Einen Kontakt anlegen, ändern oder löschen | **Ja, jedes Mal** |
| E-Mails in Ihren eigenen Konten lesen | Nein |
| Einen Entwurf speichern | **Ja, jedes Mal** |
| Einen Entwurf senden | **Ja, jedes Mal**, und nur, solange **Für mich senden** an ist |
| Eine Talk-Unterhaltung lesen, an der Sie teilnehmen, ohne sie als gelesen zu markieren | Nein |
| Eine Nachricht in einer Talk-Unterhaltung posten | **Ja, jedes Mal**, und nur, solange **Für mich senden** an ist |

Wenn Sie nach einer Talk-Unterhaltung fragen, fügen Sie ihren Link in Ihre Nachricht ein. Der Agent kann Ihre
Unterhaltungen nicht auflisten und keine über ihren Namen finden. Er weiß auch nicht, welche Sie gerade geöffnet haben.

![Die Karte für einen neuen Termin: Titel Supplier call, Beginn und Ende in UTC, die Beschreibung, die der Agent geschrieben hat, Zulassen und Ablehnen](images/apps/calendar-card.png)

### Für mich senden (Vorschau) {#send-for-me}

Der Agent sendet eine E-Mail oder postet eine Talk-Nachricht in Ihrem Namen nur, wenn Ihr Administrator das Senden
erlaubt und Sie in den Einstellungen des Bereichs **Für mich senden (Vorschau)** einschalten. Jede Nachricht zeigt
trotzdem ihre eigene Karte mit den Empfängern und wartet auf **Zulassen**. Dies ist eine Vorschau und kann Fehler
machen: Lesen Sie jede Nachricht, bevor Sie sie zulassen. Eine gesendete Nachricht lässt sich nicht zurückholen. Sie
können Für mich senden jederzeit ausschalten. Ohne Für mich senden speichert der Agent eine E-Mail als Entwurf, den Sie
selbst senden, und postet nicht in Talk.

![Das Fenster Für mich senden (Vorschau): der Schalter und was er bedeutet](images/apps/send-for-me.png)

![Die Karte für eine Talk-Nachricht: die KI-Zeile zuerst, keine KI-Kennzeichnung für die eigenen Worte der Person und die Zeile zu Für mich senden (Vorschau)](images/apps/talk-card.png)

### KI-Kennzeichnung in weiteren Apps {#other-apps-marks}

- **Kalender, Aufgaben, Kontakte:** Eine Beschreibung oder Notiz, die der Agent geschrieben hat, trägt eine
  KI-Kennzeichnung mit einer Nachweis-ID. Titel, Zeiten, Orte und Telefonnummern tragen keine, ebenso wenig Text, den
  Sie wörtlich diktiert haben.
- **E-Mail:** Eine E-Mail, die der Agent geschrieben hat, trägt die KI-Markierung von E-Mail und eine Nachweis-ID. Ist jemand
  unter den Empfängern außerhalb Ihrer Organisation, beginnt sie mit der Zeile „Diese Nachricht wurde im Auftrag von …
  mit KI verfasst.“ Eine Übersetzung oder Korrektur Ihrer eigenen Worte erhält beides nicht.
- **Talk:** Jede Nachricht, die der Agent postet, beginnt mit dieser Zeile; eine Nachricht, die er geschrieben hat,
  trägt zusätzlich eine Nachweis-ID.

![Die Karte für einen E-Mail-Entwurf an jemanden außerhalb der Organisation: die KI-Zeile als erste Zeile, die KI-Markierung von E-Mail und der signierte KI-Nachweis](images/apps/mail-card.png)

### Grenzen in weiteren Apps {#other-apps-limits}

- **Höchstens 50 Einträge je Antwort.** Gibt es mehr, sagt die Antwort das; fragen Sie nach einem kürzeren Zeitraum.
- **Private und vertrauliche Einträge** werden nicht gezeigt, außer Ihr Administrator hat den Agenten für geschützte
  Daten eingerichtet. Die Antwort zählt die ausgelassenen.
- **Kalender- und Kontaktprogramme**, die mit Nextcloud synchronisieren, etwa auf einem Telefon, können die
  KI-Kennzeichnung eines Eintrags entfernen, den sie ändern, zum Beispiel wenn Sie ihn dort bearbeiten.
- **Aktionen des Agenten** listet die Änderungen des Agenten in diesen Apps. Sie lassen sich dort nicht rückgängig
  machen: Ändern Sie sie in der App selbst zurück.

## Apps, in denen er nur liest {#read-apps}

Hat Ihr Administrator sie eingeschaltet, liest der Agent in diesen Apps (Nextcloud 32 bis 35). Dort ändert er
nichts. Er fragt jede App mit Ihrer eigenen Nextcloud-Sitzung an, sieht also nicht mehr, als Sie öffnen können.

| App | Der Agent liest | Er liest nicht |
|---|---|---|
| Notizen | Die 50 zuletzt geänderten Notizen, eine Suche in den Titeln oder eine Kategorie: Titel, Kategorie, Datum, Favorit. Den Text einer Notiz. Auch von anderen geteilte Notizen im Notizen-Ordner | Den Text einer Notiz, die ohne Download-Berechtigung geteilt ist |
| Deck | Die Boards, die Deck für Sie auflistet, und ihre Listen. Von einem Board oder einer Liste bis zu 50 Karten: Titel, Fälligkeit, erledigt, Labels, zugewiesene Personen. Den Text einer Karte | Mitglieder eines Boards, Kommentare, Anhänge, archivierte Karten |
| Lesezeichen | 50 auf einmal, neueste zuerst, oder die Suche der App: Titel, Adresse, Schlagwörter, Datum des Hinzufügens. Auch Lesezeichen in geteilten Ordnern | Benutzername und Passwort in einer Adresse oder einem Titel. Die Seite hinter der Adresse |
| Formulare | Ihre Formulare, mit Ihnen geteilte Formulare und gelistete Formulare, die allen offenstehen: Titel, Status, Enddatum, Fragen und Optionen | Antworten und ihre Anzahl. Mit wem ein Formular geteilt ist |
| Tabellen | Die Tabellen, die die App für Sie auflistet: Spalten und bis zu 100 Zeilen auf einmal | Eine Ansicht, die allein geteilt ist |
| Kollektive | Ihre Kollektive: die 100 zuletzt geänderten Seiten oder eine Suche in den Titeln. Den Text einer Seite | Seiten im Papierkorb. Ein Kollektiv, von dem nur eine Seite geteilt ist. Text ohne Download-Berechtigung |

- **Namen von Personen** in Deck und Tabellen sind die Namen, die die App anzeigt. Bei manchen ist das der
  Benutzername.
- **Geschützte Daten:** Mit den Regeln Ihres Administrators für geschützte Inhalte lässt der Agent solche Notizen und
  Seiten samt Titel weg. Eine volle Liste nennt ihre Zahl, eine Suche nicht.
- **Deck:** Eine Liste mit über 50 Karten liest er nicht bis zum Ende.
- **Formulare:** Von einem Formular über 50.000 Zeichen liest er nur die ersten Fragen.
- **Tabellen:** Eine Zelle über 50.000 Zeichen wird gekürzt.

## Woran er arbeitet {#what-it-works-on}

- Ihre eigenen Dateien: was Sie in Nextcloud öffnen können, einschließlich der Dateien, die andere mit Ihnen
  geteilt haben. Eine Datei, die ohne Download-Berechtigung mit Ihnen geteilt ist („Herunterladen und
  synchronisieren zulassen“ ausgeschaltet), ist die Ausnahme: Der Agent sieht ihren Namen und ihre Angaben, nicht
  ihren Inhalt. Ihre Nextcloud-Berechtigungen gelten für jeden Schritt; der Agent kann nichts öffnen, was Sie
  nicht öffnen können.
- In Dateien schreibt er nur in Ihre eigenen Dateien und teilt nichts mit anderen. In E-Mail und Talk kann er, was er in
  diesem Chat gelesen hat, auch Dateiinhalte, in einen Entwurf oder eine Nachricht übernehmen. Die Karte zeigt den ganzen
  Text und alle Empfänger, und er speichert oder sendet nichts, bevor Sie **Zulassen** wählen. In öffentlichen oder
  auffindbaren Talk-Unterhaltungen postet er nicht, und als geschützt gekennzeichnete Inhalte übernimmt er nicht in eine
  E-Mail oder Talk-Nachricht.
- Er liest Text-, Markdown-, CSV- und JSON-Dateien und PDFs, die Text enthalten.

## Grenzen {#limits}

- **Eine Datei oder ein Ordner pro Nachricht.** Mehrere Dateien werden nicht zusammengeführt.
- **Formate, die er nicht lesen kann:** Word-, Excel- und PowerPoint-Dateien, gescannte Seiten ohne Text und
  PDFs mit Passwort. Manche PDFs liest er nur teilweise; die Antwort sagt es dann.
- **Größen:** Textdateien bis 2 MiB und PDFs bis 10 MiB; er liest bis zu 50.000 Zeichen und 50 Seiten einer Datei.
  Was er schreibt, ist bis zu 256 KiB groß.
- **Zeit für ein PDF:** Das Lesen eines PDFs endet nach spätestens 10 Sekunden mit einer Meldung. **Stoppen** beendet es sofort.
- **Die Suche in Dateiinhalten** braucht den Volltextindex von Nextcloud. Sie kann gesperrte Dateien übersehen,
  ebenso neue oder geänderte, bis der Index aktualisiert ist.
- **„Neueste“** heißt zuletzt geändert, nicht ein Datum, das im Dokument steht.
- **Pro Nachricht:** höchstens 30 Tool-Aufrufe und 10 Änderungen. Eine aufgenommene Datei bleibt eine Stunde lang
  gültig, und eine Karte wartet bis zu zehn Minuten.
- **Antworten können falsch sein.** Der Agent kann ein Dokument falsch lesen, und eine Datei von jemand anderem
  kann Text enthalten, der ihn in die Irre führen soll. Was der Agent aus Ihren Nextcloud-Apps liest, erreicht das
  Modell als Daten gekennzeichnet; ein Modell lässt sich trotzdem noch täuschen. Prüfen Sie die Textstellen bei allem,
  was wichtig ist, und lesen Sie jede Karte, bevor Sie zustimmen.

??? info "Mehr zur experimentellen Einstellung"
    Ihr Administrator kann **Experimentell: Entwicklungsmodus** zum Testen einschalten. Mit weiteren Einstellungen
    lässt er den Agenten Whiteboard und Flow lesen, Ordner erstellen, Dateien kopieren, verschieben und teilen und in
    externen Workflow-Diensten Entwürfe speichern. In Whiteboard und Flow liest der Agent nur. In einem Workflow-Dienst
    schreibt er nur neue, inaktive Workflow-Entwürfe, auch als Kopie eines bestehenden Workflows. Sie tragen eine
    KI-Kennzeichnung, und der Agent startet keinen Workflow. Diese Tools sind ungetestet und können sich ändern. Er ist nicht für die
    tägliche Arbeit gedacht. Für Administratoren, die ihn testen:
    [Die experimentellen Apps testen](experimental-apps.md). Die Seite [Produktinformationen](product-information.md) beschreibt ihn.
