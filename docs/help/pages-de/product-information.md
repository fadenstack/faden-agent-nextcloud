# Produktinformationen {#product-information}

Wofür der Fadenstack Agent für Nextcloud da ist und wofür nicht, seine Grenzen und bekannten Risiken, was protokolliert wird, welche
Einstellungen Ihr Nextcloud-Administrator festlegen kann, wie lange er Sicherheitsupdates bekommt und wo Sie ein
Sicherheitsproblem melden. Wie Sie ihn nutzen, steht auf den anderen Seiten dieser Hilfe.

## Wofür er da ist {#what-it-is-for}

Der Fadenstack Agent für Nextcloud ist ein Assistent in Nextcloud Dateien. Er findet Ihre Dateien und Dateien, die mit
Ihnen geteilt sind, nach Namen und, wo Ihre Nextcloud eine Volltextsuche hat, nach Inhalt. Eine Suche nach
Inhalt gibt ihm die passenden Dateien, keinen Text aus dem Suchindex. Er liest Text-, Markdown-, CSV- und JSON-Dateien und PDFs, die Text enthalten, und beantwortet Fragen
dazu. Von einer Datei, die ohne Erlaubnis zum Herunterladen mit Ihnen geteilt ist, sieht der Agent nur Namen und Angaben, nicht den Inhalt. Er ist für Erwachsene, für Büroarbeit, genutzt von einer Person zur Zeit. Die App ist freie Software unter der
AGPL.

Ihr Nextcloud-Administrator legt fest, welche KI der Agent verwendet:
- **Den Fadenstack-Server Ihrer Organisation**, den Ihr Administrator verbindet. Wenn Sie jede Änderung freigeben, legt
  der Agent außerdem Textdateien an oder ersetzt sie.
- **Einen eigenen KI-Dienst**, einen OpenAI-kompatiblen KI-Dienst, den Ihre Organisation betreibt oder mietet. Nextcloud
  reicht jede Anfrage an ihn weiter. Der Agent liest dann nur: Er legt nichts an, ändert, verschiebt und löscht nichts
  und sendet weder E-Mails noch Chat-Nachrichten. Siehe [Eine eigene KI](own-ai.md).

Fadenstack betreibt keinen Server und keinen KI-Dienst für Sie.

Wenn Ihr Nextcloud-Administrator sie einschaltet, arbeitet er auch in diesen Apps, jede mit getrennt
eingestelltem Lesen und, wo angeboten, Schreiben:
- **Kalender:** Er liest Ihre Termine und legt, nachdem Sie jede Änderung erlaubt haben, einen an,
  ändert oder löscht ihn. Er lädt niemanden ein.
- **Aufgaben:** Er liest Ihre Aufgabenlisten und legt, nachdem Sie jede Änderung erlaubt haben, eine
  Aufgabe an, ändert oder löscht sie.
- **Kontakte:** Er findet und liest Kontakte und legt, nachdem Sie jede Änderung erlaubt haben,
  einen an, ändert oder löscht ihn.
- **Mail:** Er liest Ihre E-Mails und speichert, nachdem Sie es erlaubt haben, einen Entwurf; wo Ihr Administrator
  das Senden erlaubt und Sie „Für mich senden“ einschalten, kann er auch einen Entwurf in Ihrem Namen senden.
- **Talk:** Er liest eine Unterhaltung; wo Ihr Administrator das Senden erlaubt und Sie „Für mich senden“
  einschalten, kann er dort auch eine Nachricht in Ihrem Namen schreiben, nachdem Sie es erlaubt haben.
- **Notizen:** Er liest die Notizen, die Sie in Notizen sehen, auch geteilte, und den Text einer
  Notiz, die er öffnet. Er liest nur.
- **Deck:** Er liest die Boards, die Deck für Sie auflistet, mit ihren Karten. Er liest nur.
- **Lesezeichen:** Er liest Ihre Lesezeichen und die in Ordnern, die mit Ihnen geteilt sind. Er
  liest nur.
- **Formulare:** Er liest Ihre Formulare, die mit Ihnen geteilten und gelistete, die allen
  offenstehen: ihre Fragen, nie die Antworten. Er liest nur.
- **Tabellen:** Er liest die Tabellen, die die App Tabellen für Sie auflistet, mit ihren Zeilen,
  aber keine allein mit Ihnen geteilte Ansicht. Er liest nur.
- **Kollektive:** Er liest die Seiten der Kollektive, in denen Sie Mitglied sind. Er liest nur.

Mit einem eigenen KI-Dienst liest der Agent auch in diesen Apps nur.

**Sie behalten die Kontrolle.** Der Agent arbeitet auf Ihre Anweisung und fragt, bevor er etwas ändert. KI macht Fehler:
Sie kann ein Dokument falsch lesen, irreführenden Inhalten folgen oder etwas Falsches schreiben. Prüfen Sie, was er
schreibt und tut, bevor Sie sich darauf verlassen, vor allem bevor etwas gesendet, veröffentlicht, gelöscht oder bezahlt
wird. Lassen Sie ihn keine wichtigen rechtlichen, medizinischen, finanziellen oder sicherheitsrelevanten Entscheidungen
allein treffen, und nutzen Sie seine Ausgabe nie als einzige Grundlage für eine Entscheidung über eine Person.

**Nicht für Hochrisiko-Zwecke.** Der Agent ist nicht für die Zwecke gemacht, die die KI-Verordnung der EU als
Hochrisiko einstuft (Art. 6 Abs. 1 mit Anhang I oder Art. 6 Abs. 2
mit Anhang III), und wir legen fest, dass er nicht zu einem Hochrisiko-KI-System verändert oder als
solches genutzt werden soll. Insbesondere ist er nicht dafür gemacht, genutzt zu werden:

- um Personen anhand biometrischer Daten zu identifizieren oder einzuordnen oder um Emotionen zu erkennen;
- als Sicherheitsbauteil kritischer Infrastruktur, etwa für Verkehr, Wasser, Gas, Wärme oder Strom;
- in der Bildung, um über die Zulassung zu entscheiden, Lernergebnisse zu bewerten, Personen einer Bildungsstufe
  zuzuordnen oder Prüfungen auf Täuschung zu überwachen;
- im Beruf, um Bewerbungen auszuwählen oder zu ranken, über Beförderung, Kündigung oder andere Arbeitsbedingungen zu
  entscheiden, Aufgaben nach Verhalten oder Eigenschaften zuzuteilen oder zu überwachen, wie Menschen arbeiten oder sich
  verhalten;
- um über öffentliche Leistungen oder Dienste zu entscheiden, die Kreditwürdigkeit zu bewerten, Lebens- oder
  Krankenversicherungen zu bepreisen oder Notrufe einzustufen;
- für Strafverfolgung, Migration, Asyl oder Grenzkontrolle;
- um Gerichten oder Behörden zu helfen, Recht zu ermitteln oder anzuwenden, oder um Wahlen oder das Wahlverhalten zu
  beeinflussen.

Das ist eine Information zum bestimmungsgemäßen Gebrauch, keine Lizenzbedingung. Wer den Agenten für einen solchen
Zweck nutzt, nutzt ihn außerhalb seiner Zweckbestimmung und kann zum Anbieter eines Hochrisiko-KI-Systems werden, mit den
Pflichten, die dazugehören. Den vollständigen Text finden Sie unter
[Datenschutzerklärung und Bedingungen](https://fadenstack.com/de/legal/nextcloud/).

## Grenzen {#limits}

- Mit einem eigenen KI-Dienst liest der Agent nur, und es gibt keinen Verlauf zum Rückgängigmachen. Was die Liste unten
  zum Schreiben, Senden und Kennzeichnen von Dateien sagt, gilt mit dem Fadenstack-Server Ihrer Organisation. Siehe
  [Der Agent liest nur](own-ai.md#the-agent-only-reads).
- Er arbeitet mit Ihren Dateien und Dateien, die mit Ihnen geteilt sind, mit Ihren Nextcloud-Rechten: Was Sie nicht
  öffnen können, kann er auch nicht öffnen. Von einer Datei, die ohne Erlaubnis zum Herunterladen mit Ihnen geteilt ist, sieht der Agent nur Namen und Angaben, nicht den Inhalt. In Dateien schreibt er in der Standardeinrichtung nur in Ihre eigenen Dateien und gibt nichts an andere frei. Was er lesen
  kann und wie groß: siehe [Was er kann](what-it-can-do.md).
- In den meisten anderen Nextcloud-Apps arbeitet der Agent nur mit
  den getesteten Versionen der App; andere Versionen lehnt er ab. Die Versionshinweise nennen sie.
- Die Apps, in denen er nur liest, wurden mit Nextcloud 32 bis
  35 getestet.
- In Dateien schreibt er nur Textdateien (`.txt` und `.md`). Jede Änderung fragt zuerst, mit dem ganzen Text auf der Karte, was auch
  immer der Tool-Modus (**Tool-Modus**) sagt: siehe [Fragen und freigeben](ask-and-approve.md).
- Eine neue Datei kommt in einen Ordner, den Sie aufgenommen haben, oder in den Ordner der Datei, die Sie aufgenommen
  haben, neben die Dateien dort und nie über eine; die Karte zeigt ihren vollständigen Pfad. Jeden anderen Ordner
  lehnt er ab.
- Die eigenen Bildschirme der App gibt es auf Englisch, Deutsch, Spanisch, Französisch und Chinesisch. Mit einem
  Fadenstack-Server zeigt der Agent eine Leiste über Dateien, Kalender oder einer anderen App, wenn er dort etwas ändert.
  Diese Leiste gibt es nur auf Englisch. Manche Meldungen der Nextcloud-Serverseite und des Fadenstack-Servers bleiben
  englisch.
- Eine Datei, die Sie auswählen, geht nur, wenn Sie sie aufnehmen und Ihre Nachricht senden; der Chip zeigt **Nächste
  Nachricht**, oder **Nicht enthalten**, wenn Sie die Datei herausgenommen haben.
- Mit dem Fadenstack-Server Ihrer Organisation nimmt die App nur die Adresse dieses Servers in die Verbindungsrichtlinie
  der Seite auf. Mit einem eigenen KI-Dienst gehen die Anfragen der App aus Ihrem Browser nur an Nextcloud, und Nextcloud
  reicht jede Anfrage an den Dienst weiter.
- Er hört auf, wenn Sie **Stoppen** wählen. Ihre Chats und Freigaben liegen nur im Arbeitsspeicher der Seite und sind
  weg, wenn Sie sie schließen oder neu laden.
- Was er schreibt, trägt eine KI-Kennzeichnung: einen signierten Nachweis in Nextcloud und, in einer Markdown-Datei, zwei
  Zeilen am Anfang. Eine Datei, die keine Kennzeichnung braucht (eine Übersetzung, eine Korrektur, eine kurze
  Bezeichnung), wird ohne gespeichert; der Chat sagt das nur, wenn Sie **Hinweis, wenn eine Antwort kein KI-Kennzeichen
  trägt** eingeschaltet haben, mit der Zeile **Die Kennzeichnungsrichtlinie des Agenten erforderte keine neue
  KI-Kennzeichnung.** Ob eine Kennzeichnung das Einfügen übersteht, hängt vom Programm ab: siehe
  [KI-Kennzeichnung](ai-marks.md).
- Mit dem Fadenstack-Server Ihrer Organisation tragen eine Antwort, die Sie mit der Kopieren-Schaltfläche des Panels
  kopieren, und ein Chat, den Sie exportieren, eine KI-Kennzeichnung, die der Server signiert. Reiner Text und Code
  werden ohne kopiert. Solange der Server nicht signieren kann, wird nichts kopiert oder exportiert. Ist die
  Kennzeichnung auf dem Server ausgeschaltet oder wurde sie nie eingerichtet, gehen sie ohne Kennzeichnung, und das
  Panel zeigt einen Hinweis. Wo Sie solchen Text verwenden, geben Sie an, dass er KI-generiert ist.
- Ist die Kennzeichnung auf dem Fadenstack-Server Ihrer Organisation ausgeschaltet oder wurde sie nie eingerichtet,
  schreibt der Agent keine Datei: Der Werkzeugaufruf schlägt fehl.
- Ist die Kennzeichnung auf dem Fadenstack-Server Ihrer Organisation
  ausgeschaltet oder wurde sie nie eingerichtet, speichert oder sendet der Agent in einer anderen App nichts, was dort
  eine KI-Kennzeichnung braucht.
- Mit einem eigenen KI-Dienst tragen nur eine Antwort, die Sie mit der Kopieren-Schaltfläche des Panels kopieren, und ein Chat, den Sie exportieren,
  eine KI-Kennzeichnung. Text, den Sie selbst markieren und kopieren, trägt keine. Ihr Browser signiert ihren
  Nachweis mit einem Schlüssel, den er bei der ersten Nutzung erzeugt; weder Nextcloud noch ein Fadenstack-Server
  signiert ihn. Siehe [Kennzeichnung kopierter Antworten](own-ai.md#marks-on-copied-answers).
- Mit einem eigenen KI-Dienst hat jede Person höchstens eine laufende Antwort. Alle Personen zusammen haben so viele, wie
  Ihr Administrator erlaubt: standardmäßig 3, höchstens 50. Nextcloud reicht für jede Person höchstens 60 Anfragen in der Minute weiter.
  Eine Anfrage darf 8 MiB groß sein, eine Antwort 32 MiB, und eine Antwort endet nach 10 Minuten.
- In den anderen Apps erreicht er nur, was Ihr Administrator für jede App eingerichtet hat, mit Ihren Nextcloud-Rechten.
- **Kalender:** Er liest Termine von 7 Tagen zurück bis 60 Tage voraus, auf Wunsch einen Zeitraum von bis zu 400 Tagen, höchstens 50 auf einmal. Nicht öffentliche Termine lässt er aus (er erfährt nur, wie viele es sind), außer Ihr Administrator hat den Agenten für geschützte Daten eingerichtet. Er legt nur einmalige Termine ohne Gäste an, ändert nur Titel, Beschreibung und Ort eines Termins und ändert oder löscht keinen Termin mit Gästen oder Wiederholungen. Eine Beschreibung, die er geschrieben hat, trägt eine KI-Kennzeichnung; ein Titel, ein Datum oder eine kleine Korrektur nicht.
- **Aufgaben:** Er liest die offenen Aufgaben einer Liste (erledigte auf Wunsch), höchstens 50 auf einmal. Er legt nur einmalige Aufgaben mit Fälligkeitstag an und ändert Titel, Beschreibung, Fälligkeitstag, Priorität und ob eine Aufgabe erledigt ist. Eine Beschreibung, die er geschrieben hat, trägt eine KI-Kennzeichnung; ein Titel oder ein Datum nicht.
- **Kontakte:** Er findet bis zu 20 Kontakte zu einer Suche mit bis zu 80 Zeichen oder liest bis zu
  50 Kontakte eines Adressbuchs. Er schreibt Name, E-Mail-Adresse, Telefonnummer, Notiz und Kategorien eines Kontakts
  und übernimmt kein Foto von einer Webadresse. Eine Notiz, die er geschrieben hat, trägt eine KI-Kennzeichnung; Namen, Nummern und Anschriften nicht.
- Ein Kalender- oder Kontaktprogramm, das mit Nextcloud synchronisiert, etwa auf einem Telefon, kann die KI-Kennzeichnung eines Eintrags entfernen, den es ändert, zum Beispiel wenn Sie den Eintrag dort bearbeiten.
- **Mail:** Er liest die letzten 20 E-Mails eines Postfachs oder eine ganze E-Mail, nie den Inhalt von
  Anhängen. Eine E-Mail, die er schreibt, hat höchstens 64 KiB Text und 50 Empfänger. Er sendet nur einen gespeicherten Entwurf, nachdem Sie diese eine E-Mail erlaubt haben, und nur, wenn Ihr Administrator
  das Senden erlaubt und Sie **Für mich senden (Vorschau)** in den Einstellungen des Panels eingeschaltet haben; sonst
  senden Sie den Entwurf selbst in Mail. Eine gesendete E-Mail lässt sich nicht rückgängig machen, und der
  Agent erfährt nur, dass Ihr Mailserver sie angenommen hat, nicht, ob sie angekommen ist. Bearbeiten Sie den Entwurf selbst in Mail, kann Mail die Kennung des Nachweises im HTML-Teil entfernen; die Kopfzeile `X-AI-Generated` bleibt, außer Sie nehmen in Mail die Markierung als KI-generiert heraus.
- **Talk:** Er liest die Einstellungen einer Unterhaltung, ihre Mitglieder (bis zu 100, mit Name,
  Benutzer-ID und Kontoart) und ihre letzten 50 Nachrichten, ohne sie als gelesen zu markieren. Eine Nachricht, die er schreibt, hat höchstens 4.000 Zeichen, und er schreibt nur dort, wo Sie schreiben dürfen, nicht in öffentlichen oder auffindbaren Unterhaltungen, außer eine `scope_policy` erlaubt es, und nur, wenn Ihr Administrator das Senden erlaubt und Sie **Für
  mich senden (Vorschau)** eingeschaltet haben; sonst liest er in Talk nur.
- **Notizen:** Er listet die 50 zuletzt geänderten Notizen ohne ihren Text auf oder liest den Text
  einer Notiz in Teilen zu 50.000 Zeichen. Von einer Notiz, die ohne Erlaubnis zum Herunterladen mit Ihnen geteilt
  ist, sieht er nur Titel, Kategorie, Änderungsdatum und Favoritenmarkierung, nicht ihren Text. Notizen in einem Ordner mit geschützten Daten lässt er aus, auch ihre Titel; eine
  vollständige Liste nennt, wie viele es sind. Eine Regel für Dateien, die den Agenten auf bestimmte Ordner beschränkt,
  gilt nicht für Notizen; Notizen haben einen eigenen Schalter.
- **Deck:** Er liest die Listen eines Boards und bis zu 50 Karten, mit den Namen der zugewiesenen
  Menschen, wie Deck sie zeigt (bei manchen der Benutzername), oder eine Karte mit ihrer Beschreibung. Er liest keine Kommentare und keine Anhänge.
- **Lesezeichen:** Er liest 50 Lesezeichen auf einmal, die neuesten zuerst, oder die Treffer der
  Suche der App. Eine Adresse, auch eine im Titel, geht ohne einen Benutzernamen und ein Passwort, die darin stehen.
- **Formulare:** Er liest die Fragen und Optionen eines Formulars, nie seine Antworten.
- **Tabellen:** Er liest die Spalten einer Tabelle und bis zu 100 Zeilen auf einmal. Menschen und
  Gruppen in einer Zelle gehen mit dem Namen, den die App Tabellen zeigt (bei manchen Menschen der Benutzername).
- **Kollektive:** Er liest bis zu 100 Seitentitel eines Kollektivs oder den Text einer Seite in
  Teilen zu 50.000 Zeichen. Von einer Seite, die ohne Erlaubnis zum Herunterladen mit Ihnen geteilt ist, sieht er nur
  Titel, übergeordnete Seite und Änderungsdatum, nicht ihren Text. Seiten in einem Ordner mit geschützten Daten lässt er aus, auch ihre Titel; eine vollständige Liste nennt,
  wie viele es sind. Eine Regel für Dateien, die den Agenten auf bestimmte Ordner beschränkt, gilt nicht für Kollektive;
  Kollektive haben einen eigenen Schalter.

## Bekannte Risiken {#known-risks}

- Eine Datei von anderen kann in ihrem Text Anweisungen verstecken. Der Agent behandelt Dateitext als Inhalt, kann aber
  trotzdem in die Irre geführt werden. Lesen Sie jede Freigabekarte, bevor Sie zustimmen.
- Mit dem Fadenstack-Server Ihrer Organisation geht, was der Agent liest, an diesen Server und weiter an das Modell. Mit
  einem eigenen KI-Dienst reicht Nextcloud es an diesen Dienst weiter. Siehe [Ihre Daten](your-data.md) und
  [Was an den Dienst geht](own-ai.md#what-goes-to-the-service).
- Für das Rückgängigmachen und als Nachweis speichert Nextcloud den Text jeder Datei vor und nach jeder Änderung, die Sie
  freigeben, verschlüsselt, bis zu 7 Tage.
- In den anderen Apps enthält, was der Agent liest, oft Daten anderer Menschen, etwa der Menschen, die in
  einem Eintrag oder einer Nachricht genannt sind. Es geht an den Server Ihrer Organisation und das Modell oder, mit
  einem eigenen KI-Dienst, an diesen Dienst. Eine Änderung, die der Agent dort vorgenommen hat, kann er nicht
  rückgängig machen.
- Ein Termin, den der Agent anlegt, wird wie Ihre eigenen gezeigt: Menschen, mit denen Ihr Kalender geteilt ist, sehen ihn vollständig.
- Eine E-Mail, die der Agent sendet, geht in Ihrem Namen hinaus und lässt sich nicht zurückholen. Prüfen
  Sie die Empfänger und den Text auf der Karte: Er kann enthalten, was der Agent im Chat gelesen hat, auch Dateiinhalte. Eine E-Mail mit einem Empfänger außerhalb der E-Mail-Domains Ihrer Organisation, oder noch ohne Empfänger, beginnt mit der Zeile „Diese Nachricht wurde im Auftrag von `<Ihr Name>` mit KI verfasst.“; innerhalb der Organisation trägt eine E-Mail nur die Kopfzeile `X-AI-Generated`. Wo der Agent den Text geschrieben hat,
  trägt sie außerdem die Kennung eines signierten Nachweises in ihrem HTML-Teil. Senden Sie einen gespeicherten Entwurf
  selbst, ist es Ihre E-Mail: Nehmen Sie die Zeile erst heraus, wenn Sie den Text gelesen haben und ihn als Ihren eigenen
  senden.
- Eine Talk-Nachricht geht in Ihrem Namen an alle in der Unterhaltung, mit einer Benachrichtigung, und
  beginnt mit der Zeile „Diese Nachricht wurde im Auftrag von `<Ihr Name>` mit KI verfasst.“ Der Agent kann sie nicht zurücknehmen. Wie eine E-Mail kann sie enthalten, was der Agent im Chat gelesen hat, auch Dateiinhalte.
- Die experimentelle Einstellung (**Experimentell: Entwicklungsmodus**) ist nur zum Testen da, nie für den
  Produktivbetrieb. Sie entsperrt Tools für andere Nextcloud-Apps (etwa Whiteboard) und für externe Workflow-Dienste (n8n, Windmill). Sie sind ungetestet, und manche
  rufen externe Systeme auf. In diesen Apps liest der Agent nur; in einem Workflow-Dienst schreibt er nur neue, inaktive
  Workflow-Entwürfe (auch als Kopie eines bestehenden Workflows), die eine KI-Kennzeichnung tragen, und startet keinen Workflow. Ihr eigenes Cookie wird an die eigene Adresse von Nextcloud
  weitergereicht, und Ihr Schlüssel für einen externen Dienst geht an diesen Dienst.
- Das eigene Protokoll des Agenten über Tool-Aufrufe liegt nur im Arbeitsspeicher der Seite. Solange die Seite offen ist, können Sie es unter **Ihre Daten in diesem Browser** als Webseite speichern. Mit dem Fadenstack-Server Ihrer
  Organisation sind die dauerhaften Aufzeichnungen dieser Server und Nextcloud (unten). Mit einem eigenen KI-Dienst
  speichert kein Fadenstack-Server Aufzeichnungen, und was der Dienst speichert, entscheidet sein Betreiber.
- Mit einem eigenen KI-Dienst wählt Ihre Organisation den Dienst und schließt den Vertrag mit ihm. Kein Fadenstack-Server
  prüft die Anfragen oder Tool-Aufrufe. Nextcloud gibt, was der Agent liest, an den Dienst weiter, ohne personenbezogene
  Daten zu maskieren. Siehe [Eine eigene KI](own-ai.md).
- Mit einem eigenen KI-Dienst wird eine mit der Kopieren-Schaltfläche des Panels erstellte Kopie einer Antwort oder ein exportierter Chat in einer für Programme lesbaren Form als mit KI erstellt gekennzeichnet, ohne Zeitstempel.
  Die Kennzeichnung nennt einen Nachweis, den Ihr Browser signiert hat und aufbewahrt. Der Nachweis nennt weder das
  Browserprofil noch die Nextcloud-Adresse noch die Person. Wer die Kopie erhält, kann die Signatur nicht prüfen, und das
  Panel bietet in dieser Version keine Prüfung an. Jedes Skript unter dieser Nextcloud-Adresse in diesem Browserprofil kann den
  Schlüssel nutzen. Dazu gehören andere Nextcloud-Apps und Browser-Erweiterungen, die auf die Seite zugreifen können.
  Siehe
  [Was eine Kennzeichnung nicht beweist](own-ai.md#what-a-mark-does-not-prove).
- Mit einem eigenen KI-Dienst hängt es vom Dienst ab und davon, wie sein Betreiber ihn gestartet hat, ob eine Antwort
  ein Text-Wasserzeichen trägt. Siehe [Text-Wasserzeichen](own-ai.md#text-watermark).

## Was protokolliert wird {#what-is-logged}

- **Mit einem eigenen KI-Dienst** sendet die App keine Meldungen, Prüfungen oder Hashwerte an einen Fadenstack-Server. Die
  Punkte unten zum Server gelten mit dem Fadenstack-Server Ihrer Organisation.
- **Auf dem Server Ihrer Organisation** meldet die App nach Tool-Läufen und Freigaben: welches Tool lief, wie lange es
  dauerte und wie es endete, Ihre Freigabeentscheidungen und Statistiken je Chat. Nie, was gelesen oder geschrieben
  wurde. Weder Sie noch Ihr Administrator können diese Meldungen ausschalten, solange der Agent diesen Server nutzt. Beim Start meldet sie außerdem eine kurze
  Beschreibung Ihres Betriebssystems und die Version der App. Der Server behält die letzte Meldung je Gerät und entfernt
  ein Gerät, von dem er 90 Tage nichts gehört hat.
- Der Server erhält auch, was an das Modell geht (Ihre Nachrichten, die Angaben und der Text der aufgenommenen Datei und
  was die Tools lesen) und, bevor jedes Tool läuft, die ganze Eingabe dieses Tools: den zu schreibenden Text, die
  Suchwörter. Auch diese Prüfung lässt sich nicht abschalten.
- Ein Hashwert jeder Datei, die der Agent schreibt, jeder Antwort, die Sie mit der Kopieren-Schaltfläche des Panels
  kopieren, und jedes Chats, den Sie exportieren, geht an den Server, damit er die
  KI-Kennzeichnung signieren kann. Nie der Text.
- Ein Hashwert jedes Eintrags und jeder Nachricht, die der Agent in einer anderen App kennzeichnet, geht
  an den Server, damit er den Nachweis signieren kann. Nie der Text.
- **In Nextcloud** hält ein Journal für jede Änderung, die Sie freigeben, den Text der Datei vor und nach der Änderung
  verschlüsselt 7 Tage lang fest, den Beleg der Änderung ohne Text 30 weitere Tage. Eine Änderung mit unklarem Ergebnis
  bleibt, bis sie geprüft wird. Das geschieht, ob der Verlauf an ist oder nicht. Das Log von Nextcloud enthält keine
  Inhalte.
- **In diesem Browser** werden Ihre Sprache, eine Anzeigeeinstellung und das Protokoll des Agenten aufbewahrt. Das
  Protokoll sagt, welche Anfragen der Agent wann gestellt hat, welche Tools liefen, und Fehler; nie Ihre Nachrichten,
  die Antworten, Dateiinhalte oder was ein Tool bekommen hat. Es hält höchstens 500 Einträge; Einträge, die älter als
  7 Tage sind, werden gelöscht, wenn der Agent das nächste Mal hineinschreibt. **Ihre Daten in diesem Browser** in den
  Einstellungen des Panels exportiert und entfernt sie. **Problem melden** kopiert die letzten 50 Einträge des
  Protokolls, mit ersetzten Tool-Namen, nur wenn Sie **Details kopieren** wählen; die App sendet nichts.
- **In diesem Browser** bewahrt der Agent mit einem eigenen KI-Dienst außerdem den Schlüssel auf, der Ihre
  Kennzeichnungen signiert. Dazu kommen die signierten Nachweise und ein Protokoll mit höchstens 2.000 Einträgen ohne
  Inhalte. Die Datenbank dafür ist nicht verschlüsselt. **Ihre Daten in diesem Browser** entfernt sie, und die nächste
  Kopie erzeugt einen neuen Schlüssel.
- **In Nextcloud** hält mit einem eigenen KI-Dienst eine Tabelle einen Eintrag je laufender Antwort: einen Hashwert Ihrer
  Benutzer-ID, keine Inhalte. Der Eintrag wird gelöscht, wenn die Antwort endet. Ein zurückgebliebener Eintrag, etwa
  nach einem Absturz, zählt 30 Sekunden nach seiner letzten Erneuerung nicht mehr. Die nächste Antwort löscht ihn. Das
  Löschen Ihres Kontos und das Deaktivieren oder Entfernen der App löschen ihn ebenfalls. Schlägt eine Anfrage aus einem
  unerwarteten Grund fehl, schreibt die App eine Warnung in das Log von Nextcloud. Sie nennt nur die Art des Fehlers, ohne
  Inhalt, Adresse oder Schlüssel. Nextcloud fügt seine üblichen Felder hinzu, etwa den Benutzer.
- **In Nextcloud** hält das Journal für jede Änderung, die Sie in einer anderen App freigeben, den
  betroffenen Inhalt mit etwaigen Empfängern verschlüsselt 7 Tage lang fest, den Beleg ohne Inhalt 30 weitere Tage. Es ist nur ein Beleg, als Nachweis und um eine Änderung mit unklarem Ergebnis zu prüfen: Der Agent kann diese Änderungen nicht rückgängig machen.
- **In Nextcloud** halten Ihre Benutzereinstellungen fest, wenn Sie **Für mich senden (Vorschau)**
  einschalten: dass es an ist, wann Sie es eingeschaltet haben und welche Fassung des Textes Sie gesehen haben.
  Ausschalten oder das Löschen Ihres Kontos löscht das.
- **Was das Journal löscht:** Löschen Sie Ihr Nextcloud-Konto, werden Ihre Einträge sofort gelöscht. Schlägt das fehl,
  versucht es ein Hintergrundauftrag jede Stunde erneut, bis sie gelöscht sind. Kann Nextcloud diesen Auftrag nicht
  einplanen, laufen sie wie oben ab. Wird die App deaktiviert oder entfernt, werden das ganze Journal, alle offenen Freigaben und
  die gespeicherten Schlüssel für externe Workflow-Dienste gelöscht. Entfernt der Administrator die App mit `occ app:remove --keep-data`, bleiben sie erhalten. Dateien, die der Agent geschrieben hat, bleiben mit ihrer Kennzeichnung in Ihren
  Dateien.
- **Was mit einem eigenen KI-Dienst bleibt:** Wird die App deaktiviert oder entfernt, bleiben die Adresse des Dienstes
  und sein verschlüsselter API-Schlüssel in den App-Einstellungen von Nextcloud. Eine wieder eingeschaltete App arbeitet
  deshalb sofort wieder. **Schlüssel entfernen** in den Einstellungen oder
  `occ config:app:delete fadenstack_agent shared_ai_key` löscht den Schlüssel.
- Inhalte werden in kein Protokoll geschrieben, und einen Schalter dafür gibt es nicht. Das Übrige und wie Sie einen Chat
  exportieren, steht unter [Ihre Daten](your-data.md).

## Einstellungen, die Ihr Administrator festlegen kann {#settings-your-administrator-can-fix}

Ihr Nextcloud-Administrator setzt sie in der Nextcloud-Verwaltung unter „Zusätzliche Einstellungen“, im Formular
**Fadenstack Agent**, und mit dem Befehl `occ` von Nextcloud (App-Werte). Eine Änderung gilt, wenn Personen Dateien neu
laden.

| Einstellung oder App-Wert | Was sie bewirkt | Ohne Angabe |
|---|---|---|
| **Integration aktivieren** | Schaltet den Agenten für alle ein | aus |
| **Welche KI der Agent verwendet** | **Fadenstack-Server** oder **Eigener KI-Dienst**: ein OpenAI-kompatibler Dienst, an den Nextcloud jede Anfrage weiterreicht. Mit einem eigenen KI-Dienst liest der Agent nur | Fadenstack-Server |
| **Fadenstack-Serveradresse** | Der Fadenstack-Server Ihrer Organisation, mit `https://`; solange er gewählt ist, die einzige Adresse, mit der die App spricht | keine |
| **Kennung des veröffentlichten Agenten** | Der Agent, den der Fadenstack-Administrator für Nextcloud veröffentlicht hat | keine |
| **Adresse des KI-Dienstes**, **Art des Servers**, **Modell** | Der eigene KI-Dienst, seine Art und das Modell, das jede Anfrage nutzt. Die Adresse nutzt `https://`, außer unverschlüsseltes http ist erlaubt | keine; Art: OpenAI-kompatibel (andere) |
| **API-Schlüssel** | Der Schlüssel für den eigenen KI-Dienst, wenn er einen braucht. Nextcloud speichert ihn verschlüsselt, zeigt ihn nicht wieder an und gibt ihn keinem Browser. **Schlüssel entfernen** löscht ihn | keiner |
| **Antworten gleichzeitig** | Wie viele Antworten des eigenen KI-Dienstes gleichzeitig laufen, für alle Personen zusammen: 1 bis 50. Jede Person hat höchstens eine | 3 |
| **Lokale Adressen erlauben**, **Unverschlüsseltes http erlauben** | Der eigene KI-Dienst darf eine lokale oder private Adresse oder unverschlüsseltes http nutzen: siehe [Adressen](own-ai.md#addresses) | aus |
| `history_enabled` | Verlauf: Tools, um ein früheres Update einer Textdatei rückgängig zu machen, zu wiederholen oder zu prüfen, jeweils mit eigener Freigabe. Ohne Wirkung mit einem eigenen KI-Dienst | aus |
| `files_reads_enabled` | Ordnerübersicht und Freigaben: listet den Baum eines Ordners und mit wem eine Datei geteilt ist | aus |
| `scope_policy` | Was der Agent erreichen darf und wie viel er in einem Durchgang tun darf | nur Ihre eigenen Dateien, private Ausgaben, 30 Aufrufe, 10 Änderungen und 256 KiB je Durchgang |
| Mail und Talk, solange `scope_policy` nicht gesetzt ist | Ein Entwurf oder eine Talk-Nachricht darf enthalten, was der Agent im Chat gelesen hat, auch Dateiinhalte, wenn alles davon normale Daten sind; geschützte Daten und öffentliche oder auffindbare Talk-Unterhaltungen bleiben ausgeschlossen. Eine `scope_policy` ersetzt das durch ihre eigenen Regeln | gilt |
| **Kalender**, unter **Weitere Nextcloud-Apps**: darf lesen; darf Änderungen vorschlagen (nur mit Lesen) | Lesen: Der Agent liest die Kalender, die der Administrator eingerichtet hat. Schreiben: Er legt dort Termine an, ändert und löscht sie, jeweils nach Freigabe durch die Person, nie mit Gästen | aus |
| **Aufgaben**, unter **Weitere Nextcloud-Apps**: darf lesen; darf Änderungen vorschlagen (nur mit Lesen) | Lesen: die Aufgabenlisten, die der Administrator eingerichtet hat. Schreiben: Aufgaben anlegen, ändern und löschen, jeweils nach Freigabe durch die Person | aus |
| **Kontakte**, unter **Weitere Nextcloud-Apps**: darf lesen; darf Änderungen vorschlagen (nur mit Lesen) | Lesen: die Adressbücher, die der Administrator eingerichtet hat. Schreiben: Kontakte anlegen, ändern und löschen, jeweils nach Freigabe durch die Person | aus |
| **Mail**, unter **Weitere Nextcloud-Apps**: darf lesen; darf Änderungen vorschlagen (nur mit Lesen) | Lesen: die E-Mail-Konten, die der Administrator eingerichtet hat. Schreiben: Entwürfe speichern, jeweils nach Freigabe durch die Person; senden nur mit **Senden erlauben**; eine sichtbare Zeile für Empfänger außerhalb der E-Mail-Domains der Organisation oder solange es noch keine gibt | aus |
| **Talk**, unter **Weitere Nextcloud-Apps**: darf lesen; darf Änderungen vorschlagen (nur mit Lesen) | Lesen: die Unterhaltungen, die der Administrator eingerichtet hat. Schreiben: eine Nachricht im Namen der Person schreiben, nur mit **Senden erlauben**, jeweils nach ihrer Freigabe, immer mit der Zeile, dass sie im Auftrag der Person mit KI verfasst wurde | aus |
| **Notizen**, unter **Weitere Nextcloud-Apps**: darf lesen | Lesen: was der Administrator eingerichtet hat, im Rahmen dessen, was die Person dort öffnen kann. Schreiben lässt sich nicht einschalten | aus |
| **Deck**, unter **Weitere Nextcloud-Apps**: darf lesen | Lesen: was der Administrator eingerichtet hat, im Rahmen dessen, was die Person dort öffnen kann. Schreiben lässt sich nicht einschalten | aus |
| **Lesezeichen**, unter **Weitere Nextcloud-Apps**: darf lesen | Lesen: was der Administrator eingerichtet hat, im Rahmen dessen, was die Person dort öffnen kann. Schreiben lässt sich nicht einschalten | aus |
| **Formulare**, unter **Weitere Nextcloud-Apps**: darf lesen | Lesen: was der Administrator eingerichtet hat, im Rahmen dessen, was die Person dort öffnen kann. Schreiben lässt sich nicht einschalten | aus |
| **Tabellen**, unter **Weitere Nextcloud-Apps**: darf lesen | Lesen: was der Administrator eingerichtet hat, im Rahmen dessen, was die Person dort öffnen kann. Schreiben lässt sich nicht einschalten | aus |
| **Kollektive**, unter **Weitere Nextcloud-Apps**: darf lesen | Lesen: was der Administrator eingerichtet hat, im Rahmen dessen, was die Person dort öffnen kann. Schreiben lässt sich nicht einschalten | aus |
| **Die E-Mail-Domains Ihrer Organisation** | E-Mails, die der Agent an jemanden außerhalb dieser Domains oder noch an niemanden schreibt, beginnen mit einer Zeile, dass sie mit KI verfasst wurden. Die eigene Domain des Absenders zählt immer als intern | keine |
| **Senden erlauben** (Mail, Talk) | Für Personen, die in ihrem Panel **Für mich senden (Vorschau)** einschalten, darf der Agent eine E-Mail senden oder eine Talk-Nachricht schreiben. Jede Nachricht wartet weiter auf ihr Erlauben | aus |
| **Art der Daten**, je App | **Geschützt** ist für besondere Kategorien personenbezogener Daten, etwa Gesundheitsdaten. Mit ihnen arbeitet der Agent nur mit einem Fadenstack-Server, und nur, wo die Bereichsrichtlinie Ihres Administrators angibt, dass der Server dafür eingerichtet ist. Mit einem eigenen KI-Dienst lehnt er sie ab. Ob die Verarbeitung zulässig ist (Art. 9 DSGVO), prüft Ihre Organisation | Normal |
| **Experimentell: Entwicklungsmodus** | Nur zum Testen. Schaltet die Tools für die Nextcloud-Apps ein, die nicht unter **Weitere Nextcloud-Apps** stehen, und für externe Workflow-Dienste, jeweils mit eigenem App-Wert: In diesen Apps liest der Agent nur, und in einem Workflow-Dienst schreibt er nur gekennzeichnete Workflow-Entwürfe; erlaubt außerdem HTTP auf localhost | aus |

Mit einem eigenen KI-Dienst wirken die Schalter für Schreiben, Senden und den Verlauf nicht. Die experimentellen Apps
bleiben aus, und der Agent liest nur. Mit dem Fadenstack-Server Ihrer Organisation kann der Administrator die Meldungen an den Server und die Prüfung durch den Server vor jedem Tool-Lauf nicht abschalten. Auch die KI-Kennzeichnung kann er nicht abschalten. Mit einem
eigenen KI-Dienst gibt es keine Meldungen und keine Prüfungen, und der Browser kennzeichnet mit der Kopieren-Schaltfläche des Panels kopierte Antworten und exportierte Chats, wo er sie
signieren kann. Wie lange das Journal aufbewahrt wird, ist fest. Eine Richtliniendatei wie bei den anderen Agenten gibt
es nicht.

### Für Arbeitgeber in Deutschland

Die Meldungen zu Tool-Läufen und Freigaben, die der Server je Person erhält, und das Journal der freigegebenen
Änderungen zeigen, was eine Person den Agenten wann tun ließ. Weil sie sich zur Überwachung von Verhalten oder
Leistung eignen, kann die Einführung des Agenten die Zustimmung des Betriebsrats brauchen (§ 87 Abs. 1 Nr. 6 BetrVG),
und ihre Nutzung braucht eine Rechtsgrundlage (§ 26 BDSG). Die Meldungen lassen sich nicht abschalten, und wie lange
das Journal aufbewahrt wird, ist fest.

Mit einem eigenen KI-Dienst erhält kein Fadenstack-Server solche Meldungen, und der Agent nimmt keine Änderungen vor. Was
der KI-Dienst über die Anfragen speichert, entscheidet sein Betreiber.

In den anderen Apps enthält das Journal außerdem 7 Tage lang, was der Agent für die Person geschrieben oder
gesendet hat, mit den Empfängern.

Ob und seit wann eine Person **Für mich senden (Vorschau)** eingeschaltet hat, wird ebenfalls für
diese Person gespeichert.

## Sicherheitsupdates und Support {#security-updates-and-support}

Der Fadenstack Agent für Nextcloud bekommt Sicherheitsupdates mindestens bis zum **8. Dezember 2027**. Wir gehen jeder gemeldeten
Sicherheitslücke nach, beheben sie ohne unangemessene Verzögerung und sagen Ihnen Bescheid, wenn eine Lücke aktiv
ausgenutzt wird. Wir beheben Lücken nur in der neuesten Version; Ihr Nextcloud-Administrator aktualisiert die App. Halten
Sie auch Nextcloud aktuell.

- **Ein Sicherheitsproblem:** Melden Sie es vertraulich, wie es unter
  [Support und Kontakt](https://fadenstack.com/de/support/#security) und in unserer
  [security.txt](https://fadenstack.com/.well-known/security.txt) steht. Nie in einem öffentlichen Issue.
- **Hilfe und andere Fragen:** [Support und Kontakt](https://fadenstack.com/de/support/). Der Quellcode und der
  Issue-Tracker liegen unter [faden-agent-nextcloud](https://github.com/fadenstack/faden-agent-nextcloud).
- **Datenschutzerklärung und Bedingungen:** [fadenstack.com/de/legal/nextcloud](https://fadenstack.com/de/legal/nextcloud/).
