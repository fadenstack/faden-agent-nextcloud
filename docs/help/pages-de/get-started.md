# Erste Schritte {#get-started}

Um den Agenten zu nutzen, installiert Ihr Nextcloud-Administrator die App und verbindet sie mit dem
Fadenstack-Server Ihrer Organisation, und der Fadenstack-Administrator gibt Ihnen Zugriff auf den Agenten. Dann
öffnen Sie Dateien und melden sich einmal pro Besuch an.

![Die obere Leiste von Dateien mit der Fadenstack-Schaltfläche links neben den Benachrichtigungen](images/start/top-bar.png)

## Was Sie brauchen {#what-you-need}

- Ein Nextcloud-Konto auf einem Nextcloud-Server der Version 31 bis 35, auf dem der Administrator die App
  installiert und aktiviert hat.
- Ein Fadenstack-Konto auf dem Fadenstack-Server Ihrer Organisation, mit Zugriff auf den Agenten, den Ihr
  Administrator verbunden hat. Den Zugriff gibt der Administrator in der Fadenstack-Konsole (siehe
  [Agenten und Add-ins](../../administer/agents.md)).
- Einen aktuellen Browser. Der Agent läuft in der Nextcloud-Seite; auf Ihrem Computer wird nichts installiert.

## Den Agenten öffnen {#open-the-agent}

1. Öffnen Sie **Dateien** in Nextcloud.
2. Wählen Sie die Fadenstack-Schaltfläche in der oberen Leiste.

Das Panel öffnet sich rechts. Bei jedem Besuch fragt es beim ersten Mal nach der Anmeldung: siehe
[Anmelden](sign-in.md).

Sie können es auch von einer Datei aus öffnen: Öffnen Sie das Menü **Aktionen** einer Datei und wählen Sie
**Fadenstack fragen**. Die Datei ist dann schon für Ihre nächste Nachricht aufgenommen. Im Vollbild-Editor Text
öffnet die Schaltfläche in der Titelleiste dasselbe Panel.

## Die Lizenz {#the-licence}

Die App ist freie Software unter der GNU Affero General Public License, Version 3 oder neuer (AGPL-3.0-or-later).
Sie können sie nutzen, ohne dafür zu bezahlen. Der Fadenstack-Server Ihrer Organisation und die Modelle, die er
anbietet, gehören Ihrer Organisation. Ihr Quellcode liegt unter
[github.com/fadenstack/faden-agent-nextcloud](https://github.com/fadenstack/faden-agent-nextcloud): Öffnen Sie die
Einstellungen (das Zahnrad in der Kopfzeile des Panels) und wählen Sie **Quellcode (AGPL-3.0)**.

## Für Administratoren: die App installieren und verbinden {#install}

Der Nextcloud-Administrator tut das einmal für alle.

1. Öffnen Sie in Nextcloud **Apps**, suchen Sie **Fadenstack Agent** und wählen Sie **Herunterladen und
   aktivieren**.
2. Öffnen Sie **Administrationseinstellungen**, dann **Zusätzliche Einstellungen**, und suchen Sie **Fadenstack Agent**.
3. Schalten Sie **Integration aktivieren** ein.
4. Tragen Sie bei **Fadenstack-Serveradresse** die Adresse Ihres Fadenstack-Servers ein, z. B.
   `https://ai.example.internal`. Sie muss mit `https://` beginnen.
5. Tragen Sie bei **Kennung des veröffentlichten Agenten** den Agenten ein, den der Fadenstack-Administrator für
   Nextcloud veröffentlicht hat.
6. Wählen Sie **Speichern**. Die Benutzer laden ihre geöffneten Nextcloud-Seiten neu, um die neuen Einstellungen zu verwenden.

![Der Bereich Fadenstack Agent unter Zusätzliche Einstellungen: der Schalter Integration aktivieren, Fadenstack-Serveradresse, Kennung des veröffentlichten Agenten, der Schalter Experimentell: Entwicklungsmodus (aus) mit seiner Warnung, und Speichern](images/start/admin-settings.png)

### Den Agenten auf Ihrem Server einrichten {#agent}

Auf dem Fadenstack-Server legt der Administrator den Agenten aus der Agentendefinition der App an,
[contracts/nextcloud-agent.json](https://github.com/fadenstack/faden-agent-nextcloud/blob/main/contracts/nextcloud-agent.json), wählt das Modell und veröffentlicht ihn. Die Definition bringt die
Anweisungen des Agenten und seinen Werkzeugvertrag mit: Jede Änderung und jede Nachricht braucht die Zustimmung der
Person, unabhängig vom Werkzeugmodus. Jede Version der App enthält die Datei auch als
`nextcloud-agent-<Version>.json` mit ihrer SHA-256-Prüfsumme. Danach gibt der Administrator den Benutzern
Zugriff auf den Agenten und erlaubt der Nextcloud-Adresse, den Server aus dem Browser aufzurufen.

Nach dem Update auf die Nextcloud-App 0.3.0 importiert der Administrator die Definition erneut. Sie hat jetzt
41 Tools.

### Weitere Nextcloud-Apps {#other-apps}

Der Agent arbeitet in Dateien. Unter **Weitere Nextcloud-Apps** auf derselben Einstellungsseite kann der
Nextcloud-Administrator ihn auch in Kalender, Aufgaben, Kontakte, E-Mail und Talk arbeiten und in Notizen, Deck,
Lesezeichen, Formulare, Tabellen und Kollektive lesen lassen. Alles dort ist aus, bis es eingeschaltet wird.

![Weitere Nextcloud-Apps in den Administrationseinstellungen: je eine Karte für Kalender, Aufgaben und Kontakte mit den Schaltern zum Lesen und zum Vorschlagen von Änderungen, den Kalendern, Aufgabenlisten oder Adressbüchern und normalen oder geschützten Daten](images/start/reads-de-top.png)

- Für jede App: **Der Agent darf in … lesen** und getrennt davon **Der Agent darf Änderungen in … vorschlagen**. Jede
  Änderung wartet weiter auf die Zustimmung der Person.
- Die Sammlungen: Kalender, Aufgabenlisten und Adressbücher mit ihrem Namen im Konto jeder Person (zum Beispiel
  `personal` oder `contacts`). Für E-Mail und Talk bedeutet `personal` die eigenen Konten und Unterhaltungen jeder
  Person.
- **Art der Daten**: **Normal** oder **Geschützt** für besondere Kategorien von Daten, nur mit einem dafür
  eingerichteten Fadenstack-Server.
- Für E-Mail und Talk lässt **Senden erlauben** den Agenten eine E-Mail senden oder eine Talk-Nachricht schreiben,
  für Personen, die in ihrem Bereich **Für mich senden** einschalten. Jede Nachricht wartet weiter auf ihr Erlauben.
- **Die E-Mail-Domains Ihrer Organisation**: Eine E-Mail, die der Agent an jemanden außerhalb davon schreibt, beginnt
  mit einer Zeile, die sagt, dass sie mit KI verfasst wurde.
- **Voraussetzung:** Diese Apps arbeiten über die eigenen Schnittstellen von Nextcloud unter seiner eigenen Adresse,
  `overwrite.cli.url` in `config.php`. Sie muss eine HTTPS-Adresse sein, die der Nextcloud-Server selbst erreicht.
  Sonst kann der Agent diese Apps nicht öffnen und sagt das.
- **Versionen von E-Mail und Talk:** Der Agent arbeitet mit E-Mail ab 5.13.1 und späteren Versionen von 5.13. Mit Talk
  arbeitet er ab 23.0.15, 24.0.9 und 25.0.7 und mit späteren Versionen derselben Reihe (23.0, 24.0, 25.0). Ist eine
  andere Version installiert, sagt das die Karte der App und nennt die unterstützten Versionen. Der Agent kann dann in
  dieser App nicht arbeiten.

![Weitere Nextcloud-Apps, zweiter Teil: die Karten für E-Mail und Talk, jeweils mit Senden erlauben und personal, und in der E-Mail-Karte die E-Mail-Domains der Organisation](images/start/other-apps-sending.png)

??? info "Mehr zu den Einstellungen des Administrators"
    - Der Zugriff jedes Benutzers auf Nextcloud kommt immer aus seiner eigenen Nextcloud-Sitzung. Die App speichert
      kein Administratorpasswort und kein gemeinsames Konto.
    - **Experimentell: Entwicklungsmodus** ist standardmäßig aus. Er dient nur zum Testen, nie für den
      Produktivbetrieb. Siehe [Produktinformationen](product-information.md) und, bevor Sie ihn testen,
      [Die experimentellen Apps testen](experimental-apps.md).
    - Der Entwicklungsmodus schaltet Tools für Whiteboard und Flow frei, in denen der Agent nur liest, und Datei-Tools,
      die Ordner erstellen und Dateien kopieren, verschieben oder teilen.
    - Er schaltet auch externe Workflow-Dienste frei. Dort schreibt der Agent nur neue, inaktive Entwürfe mit
      KI-Kennzeichnung und startet keinen Workflow.
    - Wird die App deaktiviert oder entfernt, löscht sie ihre Aufzeichnungen der Änderungen des Agenten und die
      Schlüssel, die Benutzer für externe Workflow-Dienste gespeichert haben (siehe [Ihre Daten](your-data.md)). Die
      Einstellungen der Organisation bleiben. Um die App zu entfernen und dies zu behalten, verwenden Sie
      `occ app:remove --keep-data fadenstack_agent`.

### Apps, in denen der Agent nur liest {#reading-apps}

Notizen, Deck, Lesezeichen, Formulare, Tabellen und Kollektive haben je einen Schalter: **Der Agent darf in … lesen**.
Einen Schalter für Änderungen gibt es nicht. Das Update auf die Nextcloud-App 0.3.0 schaltet diese Apps aus, auch
die, die der Entwicklungsmodus eingeschaltet hatte.

![Weiter unten: die Karten für Notizen, Deck, Lesezeichen und Formulare, jeweils mit Nur lesen, dem Schalter zum Lesen und personal im Feld](images/start/reads-de-notes.png)

![Am Ende: die Karten für Formulare, Tabellen und Kollektive, jeweils mit Nur lesen, und die Schaltfläche Speichern](images/start/reads-de-forms.png)

- Geben Sie im Feld unter dem Schalter `personal` ein für alles, was jede Person in der App sieht. Für Deck,
  Tabellen und Kollektive können Sie es mit Board-, Tabellen- oder Kollektiv-IDs eingrenzen, durch Kommas getrennt.
- **Art der Daten** funktioniert wie bei den anderen Apps.
- Eine Regel, die den Agenten in Dateien auf einen Ordner begrenzt, begrenzt Notizen und Kollektive nicht. Sie haben
  ihren eigenen Schalter.
- **Versionen:** Ist eine andere Version installiert, zeigt die Karte **Version nicht unterstützt**, und der Agent
  arbeitet nicht in dieser App. „Ab“ heißt: bis zur nächsten Hauptversion.
    - Notizen: 5.0.2 oder später 5.0, und ab 6.1.0
    - Deck: 1.16.9, 1.17.8, 1.18.7 oder 1.19.0, oder später in derselben Reihe
    - Lesezeichen: ab 16.2.8 in 16.2, und ab 17.0.0 in 17.0
    - Formulare: ab 5.3.11
    - Tabellen: 1.0.10 oder später 1.0, und ab 2.4.0
    - Kollektive: ab 4.7.1

## Wenn es nicht funktioniert {#when-it-does-not-work}

| Sie sehen | Was zu tun ist |
|---|---|
| **Bitten Sie Ihre Administration, Fadenstack Agent unter Zusätzliche Einstellungen einzurichten und zu aktivieren.** | Die App ist installiert, aber noch nicht verbunden. Ihr Nextcloud-Administrator führt die obigen Schritte aus |
| Keine Fadenstack-Schaltfläche in der oberen Leiste | Die App ist für Sie nicht aktiviert. Fragen Sie Ihren Nextcloud-Administrator |
| **Verbindung nicht verfügbar** in **Details zum Assistenten** | Die Adresse des Fadenstack-Servers in den Einstellungen von Nextcloud ist nicht gültig. Fragen Sie Ihren Nextcloud-Administrator |

Mehr unter [Wenn es nicht funktioniert](troubleshooting.md).
