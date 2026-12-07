# Die experimentellen Apps testen {#test-the-experimental-apps}

Für Administratoren. **Experimentell: Entwicklungsmodus** in den Einstellungen der App öffnet Tools für weitere
Nextcloud-Apps und für Workflow-Engines. Sie sind nur zum Testen gedacht: ungetestet, nicht Teil des Release, und sie
können sich ändern. In diesen Apps liest der Agent nur; in einem Workflow-Dienst schreibt er nur neue, inaktive
Workflow-Entwürfe (auch als Kopie eines bestehenden Workflows), die eine KI-Kennzeichnung tragen, und startet keinen
Workflow. Diese Seite beschreibt, wie Sie sie testen, ohne die Arbeit Ihrer Organisation zu gefährden.

## Was Sie vorher wissen sollten {#what-to-know-first}

- **Die Apps:** Deck, Tables, Collectives, Forms, Notes, Bookmarks, Whiteboard und Flow, die Workflow-Engines Windmill
  und n8n sowie das Lesen von Agent-Dateien. Der Entwicklungsmodus öffnet auch Datei-Tools: Ordner erstellen sowie
  Dateien kopieren, verschieben und teilen.
- **Nur Lesen.** In Deck, Tables, Collectives, Forms, Notes, Bookmarks, Whiteboard und Flow liest der Agent und ändert
  nichts, gleich was Sie einstellen.
- **Workflow-Engines: nur neue Entwürfe.** In Windmill und n8n kann der Agent einen neuen, inaktiven Workflow-Entwurf
  speichern, auch als Kopie eines Workflows, den die Person lesen darf. Jeder Entwurf trägt eine signierte
  KI-Kennzeichnung. Der Agent startet keinen Workflow; eine Person kann einen gespeicherten Entwurf aber in Windmill
  oder n8n von Hand ausführen.
- **Was der Agent liest, geht an Ihren Fadenstack-Server und dessen Modell**, wie bei den anderen Apps.
- **Teilen gibt einer anderen Person Zugriff.** Das Tool zum Teilen teilt eine Datei schreibgeschützt mit einer Person.
- Jeder Entwurf und jede Änderung an Dateien wartet weiterhin auf die Freigabe der Person auf ihrer Karte.

## Wo Sie testen {#where-to-test}

- In einer eigenen Test-Nextcloud, mit Testkonten und Testdaten. Nie in der Nextcloud, in der Ihre Organisation
  arbeitet.
- Legen Sie vorher eine Sicherung oder einen Snapshot der Test-Nextcloud an.
- Nutzen Sie einen Test-Agenten auf Ihrem Fadenstack-Server, nicht den Agenten Ihrer Organisation.

## Einrichten {#set-it-up}

1. **Auf Ihrem Fadenstack-Server** veröffentlichen Sie einen Test-Agenten, dessen Definition die Tools der Apps
   ergänzt, die Sie testen. Die empfohlene Agent-Definition dieser App enthält sie nicht. Tragen Sie in den
   Einstellungen der Test-Nextcloud die Kennung dieses Agenten unter **Kennung des veröffentlichten Agenten** ein.
2. **In Nextcloud** schalten Sie unter **Verwaltungseinstellungen → Zusätzliche Einstellungen → Fadenstack Agent** den
   **Experimentell: Entwicklungsmodus** ein und speichern, oder Sie führen
   `occ config:app:set fadenstack_agent development --value=1` aus.
3. **Für jede App** mit `occ`. Die Einstellungsseite zeigt nur die Apps unter **Weitere Nextcloud-Apps** und lehnt die
   anderen ab. Alle Apps teilen sich eine Einstellung, `provider_policy`: ein JSON-Dokument mit einem Abschnitt je App,
   und die Einstellungsseite schreibt die Abschnitte ihrer Apps hinein. Lesen Sie es deshalb zuerst, ergänzen Sie Ihre
   Abschnitte und schreiben Sie das ganze Dokument zurück:

    ```sh
    occ config:app:get fadenstack_agent provider_policy
    ```

    Ein Abschnitt hat `enabled` (`true` oder `false`), `collections` (was der Agent lesen darf, 1 bis 8 Werte, siehe
    die Tabelle unten) und `sourceClass` (`standard`, oder `protected` für besondere Kategorien personenbezogener
    Daten). Ein Beispiel für Notes, Lesen in den eigenen Notizen jeder Person. Es enthält nur Notes: Behalten Sie jeden
    Abschnitt, den Sie gelesen haben, etwa den von Calendar.

    ```sh
    occ config:app:set fadenstack_agent provider_policy --value='{"version":1,"notes":{"enabled":true,"collections":["personal"],"sourceClass":"standard"}}'
    occ config:app:set fadenstack_agent provider_reads_enabled --value=1
    ```

    Für Workflow-Entwürfe hat der Abschnitt von Windmill oder n8n zusätzlich `"writesEnabled":true`, und
    `provider_writes_enabled` ist auf `1` gesetzt. Entwürfe brauchen außerdem eine eigene `scope_policy`: Ihre `tools`
    führen `nc_windmill_draft` oder `nc_n8n_draft` auf, ihre `destinationAudiences` enthalten `private`, und ihre
    `movements` enthalten `{"source":"standard","destination":"private"}`. Bei den anderen Apps ändert
    `writesEnabled` nichts.

4. Laden Sie die Nextcloud-Seite neu. Ab dann bietet der Agent die Tools der App an.

| App | `collections` |
|---|---|
| Deck | Nummern der Boards |
| Tables | Nummern der Tabellen |
| Collectives | Nummern der Collectives |
| Forms | Nummern der Formulare, oder `personal` für die Formulare, deren Eigentümer die Person ist |
| Notes, Bookmarks | `personal`: die eigenen Notizen oder Lesezeichen der Person |
| Whiteboard, Flow | `personal`, sonst nichts |
| Windmill, n8n | Die Namen der Engine-Verbindungen, die Sie eingerichtet haben; siehe [Workflow-Engines](https://github.com/fadenstack/faden-agent-nextcloud/blob/main/docs/workflow-engines.md) (Englisch) |
| Agent-Dateien (`agentfile`) | Nummern der Dateien |

Die Datei-Tools haben eigene Werte, jeweils auf `1` gesetzt: `folder_create_enabled` für das Erstellen von Ordnern und
`files_mutations_enabled` für das Kopieren, Verschieben und schreibgeschützte Teilen von Dateien. Kopieren, Verschieben
und Teilen brauchen außerdem eine eigene `scope_policy`, die `nc_files_copy`, `nc_files_move` und
`nc_files_share_readonly` aufführt; siehe die
[Anleitung für Administratoren](https://github.com/fadenstack/faden-agent-nextcloud/blob/main/docs/admin-guide.md)
(Englisch).

Die Versionen, mit denen die Tools geprüft wurden: Collectives 4.7.1, Forms 5.4.1, Notes 6.1.0, Bookmarks 17.0.0,
Whiteboard 2.1.2 und Flow (workflowengine 3.0.0) auf Nextcloud 35.0.2; Windmill 1.841.0 und n8n 2.43.8. Für Deck und
Tables ist keine Version festgehalten.

## Was schiefgehen kann {#what-can-go-wrong}

- **Entwürfe bleiben in der Engine**, bis jemand sie dort löscht. Für einen Entwurf gibt es kein Rückgängig; löschen
  Sie ihn in Windmill oder n8n.
- **Ein gespeicherter Entwurf lässt sich von Hand ausführen** in Windmill oder n8n; was er dann tut, bestimmt der
  Workflow.
- **Kein Rückgängig für verschobene, kopierte oder geteilte Dateien.** Rückgängig und Wiederholen gibt es nur für die
  Textdateien, die der Agent schreibt. Verschieben Sie eine Datei zurück, löschen Sie eine Kopie oder beenden Sie eine
  Freigabe in Dateien.
- **HTTP auf localhost:** Der Entwicklungsmodus akzeptiert auch eine Fadenstack-Serveradresse über HTTP auf localhost.
- **n8n mit OAuth:** Eine Person kann n8n weiterhin mit OAuth verbinden, in diesem Release führt das aber zu keinem
  Lauf.

## Ausschalten {#switch-it-off}

1. Schalten Sie **Experimentell: Entwicklungsmodus** aus, oder führen Sie
   `occ config:app:set fadenstack_agent development --value=0` aus. Ab dem nächsten Laden der Seite sind die Tools
   dieser Apps fort; die Apps unter **Weitere Nextcloud-Apps** arbeiten weiter.
2. Entfernen Sie, was Sie ergänzt haben:
    - die Abschnitte dieser Apps aus `provider_policy` (schreiben Sie das Dokument ohne sie zurück);
    - `folder_create_enabled` und `files_mutations_enabled`, jeweils mit
      `occ config:app:delete fadenstack_agent <name>`. Einen Wert `file_provenance_enabled` aus einer früheren
      Version liest die App nicht mehr; Sie können ihn ebenso löschen.

    Speichern Sie danach einmal die Einstellungsseite: Sie setzt die Schalter für Lesen und Ändern passend zu den
    verbleibenden Apps.
3. Nehmen Sie die Tools aus dem Test-Agenten heraus, oder nutzen Sie ihn nicht mehr.

Was bleibt: Die Entwürfe, die der Agent gespeichert hat, bleiben in Windmill oder n8n, mit ihrer KI-Kennzeichnung;
Ordner, Kopien und Freigaben bleiben in Dateien. Die Schlüssel der Personen für Workflow-Engines bleiben gespeichert;
Deaktivieren oder Entfernen der App löscht sie, zusammen mit ihrem Aktionsjournal (`occ app:remove --keep-data`
behält beides).

## Melden, was Sie finden {#report-what-you-find}

- Einen Fehler: als Issue im Repository der App, <https://github.com/fadenstack/faden-agent-nextcloud/issues>, ohne
  personenbezogene Daten.
- Ein Sicherheitsproblem: Melden Sie es, wie die [Support-Seite von Fadenstack](https://fadenstack.com/de/support/)
  es beschreibt, nie in einem öffentlichen Issue.
