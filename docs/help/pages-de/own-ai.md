# Eine eigene KI {#your-own-ai}

Ihr Nextcloud-Administrator legt fest, welche KI der Fadenstack Agent für Nextcloud verwendet: den Fadenstack-Server Ihrer Organisation oder einen eigenen KI-Dienst. Im Panel des Agenten können Sie keine eigene KI anbinden.

## Wenn Sie den Agenten nutzen {#if-you-use-the-agent}

Mit einem eigenen KI-Dienst gilt:

- Die Antworten kommen von dem Dienst, den Ihr Administrator gewählt hat. Das Panel nennt diesen Dienst.
- Der Agent liest nur. Er legt nichts an, ändert, verschiebt und löscht nichts und sendet weder Mails noch Chat-Nachrichten.
- Eine Antwort, die Sie aus dem Panel kopieren, ist als KI-generiert gekennzeichnet. Siehe [KI-Kennzeichnung](ai-marks.md) und [Kennzeichnung kopierter Antworten](#marks-on-copied-answers).
- Die Nachweise dieser Kennzeichnungen und ihren Schlüssel können Sie unter **Ihre Daten in diesem Browser** in den Einstellungen des Panels entfernen. Siehe [Ihre Daten](your-data.md#your-data-in-this-browser).

Die anderen Agenten von Fadenstack können mit einer eigenen KI arbeiten: der Browser-Agent, die Office-Add-ins und die Desktop-App. Siehe [Der Browser-Agent](../../use/browser-agent.md) und [Office-Add-ins](../../use/office-add-ins.md).

## Was ein eigener KI-Dienst ist {#what-an-own-ai-service-is}

Dieser Teil und alles Weitere richten sich an Nextcloud-Administratoren.

Ein eigener KI-Dienst ist ein OpenAI-kompatibler KI-Dienst, den Sie selbst betreiben oder mieten. Der Agent arbeitet dann ohne Fadenstack-Server.

- Die Browser der Benutzer sprechen nur mit Nextcloud. Nextcloud schickt jede Anfrage an den Dienst und reicht die Antwort weiter, während sie eintrifft.
- Nextcloud speichert den API-Schlüssel verschlüsselt, mit seiner eigenen Verschlüsselung. Es zeigt den Schlüssel nicht wieder an, auch Administratoren nicht. Browser erhalten ihn nicht.
- Nur ein Administrator kann Adresse, Schlüssel oder Modell ändern. Jede Anfrage nutzt das gespeicherte Modell.

Als **Art des Servers** gibt es OpenAI-kompatibel (andere), OpenAI, Azure OpenAI, Ollama, LM Studio, vLLM, SGLang, llama.cpp, LiteLLM, OpenRouter und Mistral. Die Art bestimmt die Einzelheiten jeder Anfrage.

## Bevor Sie beginnen {#before-you-start}

- Sie sind Nextcloud-Administrator.
- Sie haben einen OpenAI-kompatiblen KI-Dienst und kennen seine Adresse.
- Nextcloud selbst wird über HTTPS geöffnet. Unter einer Nextcloud-Adresse mit einfachem http lehnt das Panel jede Frage ab, und **Verbindung prüfen** läuft nicht.

??? info "Mehr zu HTTPS"
    Es geht um die Adresse von Nextcloud, nicht um die des KI-Dienstes. Für einen Test auf einem einzelnen Computer erlaubt der Entwicklungsmodus http unter einer localhost-Adresse: `occ config:app:set fadenstack_agent development --value=1`. Er schaltet auch Funktionen ein, die noch nicht veröffentlicht sind. Nutzen Sie ihn deshalb nicht im laufenden Betrieb.

## Einen eigenen KI-Dienst einrichten {#set-up-an-own-ai-service}

![Die Einstellungen des Agenten mit eigenem KI-Dienst: Ollama unter https://ai.example.internal/v1, das Modell qwen3:4b, 3 Antworten gleichzeitig](images/own-ai/own-ai-settings.png)

1. Öffnen Sie **Verwaltungseinstellungen → Zusätzliche Einstellungen → Fadenstack Agent**.
2. Wählen Sie unter **Welche KI der Agent verwendet** die Option **Eigener KI-Dienst**. Der Agent wechselt, wenn Sie speichern.
3. Geben Sie die **Adresse des KI-Dienstes** ein und wählen Sie die **Art des Servers**. Die Adresse ist OpenAI-kompatibel und endet meist auf `/v1`.
4. Geben Sie den **API-Schlüssel** ein, wenn der Dienst einen braucht.
5. Legen Sie **Antworten gleichzeitig** fest. Schalten Sie **Lokale Adressen erlauben** oder **Unverschlüsseltes http erlauben** ein, wenn Ihr Dienst es braucht: siehe [Adressen](#addresses).
6. Klicken Sie auf **Speichern** und dann auf **Modelle laden**. Wählen Sie ein Modell unter **Modelle des Dienstes**. Es erscheint in **Modell**. Ein selbst eingegebener Name in **Modell** hat Vorrang vor der Liste. Speichern Sie erneut.
7. Klicken Sie auf **Verbindung prüfen**. Lesen Sie die Ergebnisse und den Hinweis zum Text-Wasserzeichen.
   ![Das Prüfergebnis für Ollama: eine Warnung zum fehlenden Text-Wasserzeichen, drei Ergebnisse und die Meldung, dass die Verbindung funktioniert](images/own-ai/own-ai-check.png)
8. Schalten Sie **Integration aktivieren** ein und klicken Sie auf **Speichern**.

Die Benutzer sehen die Änderung, wenn sie ihre geöffneten Nextcloud-Seiten neu laden.

??? info "Mehr zur Prüfung"
    Die Prüfung zeigt Tool-Nutzung, Bilder und Probleme sowie bei Ollama, vLLM und SGLang die Kontextlänge. Das Panel nutzt ihr Ergebnis. Speichern Sie eine neue Adresse, ein neues Modell oder eine neue Art, wird das Ergebnis gelöscht. Prüfen Sie danach erneut. Modelle laden und prüfen können Sie schon, bevor **Integration aktivieren** eingeschaltet ist.

??? info "Beispiel: OpenRouter"
    OpenRouter ist hier ein Beispiel, keine Empfehlung. Manche Dienste, etwa OpenRouter, geben jede Anfrage an den Anbieter des gewählten Modells weiter. Dieser Anbieter erhält dann dieselben Daten wie der Dienst: siehe [Was an den Dienst geht](#what-goes-to-the-service). Nennen Sie auch diesen Anbieter in der Datenschutzerklärung Ihrer Organisation, und prüfen Sie, wo er Daten verarbeitet.

    ![Die Einstellungen des Agenten mit eigenem KI-Dienst: OpenRouter unter https://openrouter.ai/api/v1, Modell qwen/qwen3-14b, 3 Antworten gleichzeitig](images/own-ai/own-ai-settings-openrouter.png)

    ![Das Prüfergebnis für OpenRouter: eine Warnung, dass offen ist, ob Text ein Wasserzeichen bekommt, zwei Ergebnisse und die Erfolgsmeldung](images/own-ai/own-ai-check-openrouter.png)

## Was an den Dienst geht {#what-goes-to-the-service}

Die Fragen der Benutzer gehen an Ihren KI-Dienst. Ebenso gehen die Namen von Dateien und Ordnern dorthin, die der Agent für sie findet oder auflistet. Das gilt auch für die Inhalte von Dateien, Mails, Chats, Kalendereinträgen, Kontakten und Aufgaben, die er für sie liest. Jede Frage enthält auch die Zeitzone und die Ortszeit des Benutzers.

Nennen Sie den Dienst in der Datenschutzerklärung Ihrer Organisation.

## Der Agent liest nur {#the-agent-only-reads}

Für Änderungen, das Senden, das Rückgängigmachen und die experimentellen Apps brauchen Sie einen Fadenstack-Server.

| Funktion | Fadenstack-Server | Eigener KI-Dienst (von Ihrem Administrator eingerichtet) |
|---|---|---|
| Dateien finden und lesen; Kalender, Aufgaben, Kontakte, E-Mail und Talk lesen, wenn eingeschaltet | Ja | Ja |
| `.md`- und `.txt`-Dateien anlegen oder ersetzen | Ja | Nein |
| Termine, Aufgaben und Kontakte anlegen, ändern oder löschen; E-Mail-Entwürfe speichern | Wenn Schreiben eingeschaltet ist | Nein |
| Einen E-Mail-Entwurf senden oder in Talk schreiben, mit **Für mich senden (Vorschau)** | Wenn Ihr Administrator das Senden erlaubt | Nein |
| Rückgängig machen und wiederholen | Wenn der Verlauf eingeschaltet ist | Nein |
| [Experimentelle Apps](experimental-apps.md), nur zum Testen | Wenn **Experimentell: Entwicklungsmodus** eingeschaltet ist | Nein |
| KI-Kennzeichnung | An allem, was der Agent schreibt, und an kopierten Antworten, vom Server signiert | Nur an kopierten Antworten, wenn der Browser sie signieren kann |
| Regeln Ihrer Organisation: Tool-Modi, zeitlich begrenzte Berechtigungen, den Agenten für alle abschalten | Ja | Nein. Ihr Administrator kann den Agenten in Nextcloud abschalten. |
| Personenbezogene Daten maskieren, bevor das Modell sie sieht | Wenn Ihre Organisation es einschaltet | Nein. Nextcloud gibt sie unverändert weiter. |
| Aufzeichnungen von Anfragen, Tool-Aufrufen und Freigaben | Ja | Keine Fadenstack-Aufzeichnungen. Das Nextcloud-Protokoll erhält keine Inhalte. Was der Dienst speichert, entscheidet sein Betreiber. |

## Grenzen {#limits}

- Jeder Benutzer hat höchstens eine laufende Antwort. Alle Benutzer zusammen haben so viele, wie **Antworten gleichzeitig** erlaubt: standardmäßig 3, höchstens 50.
- Jede laufende Antwort belegt einen PHP-Worker. Halten Sie **Antworten gleichzeitig** deutlich unter `pm.max_children` von PHP-FPM.
- Eine Anfrage darf 8 MiB groß sein, eine Antwort 32 MiB. Eine Antwort endet nach 10 Minuten.
- Wird eine Antwort angehalten, endet sie in Nextcloud, und die Anfrage an den Dienst endet auch.

## Adressen {#addresses}

- Adressen nutzen standardmäßig https.
- Einfaches http braucht **Unverschlüsseltes http erlauben**. Es geht dann nur an den Computer, auf dem Nextcloud läuft, oder bei erlaubten lokalen Adressen ins lokale Netz.
- Lokale und private Adressen brauchen **Lokale Adressen erlauben**, außer Nextclouds eigene Einstellung `allow_local_remote_servers` erlaubt sie.
- Nextcloud prüft Zertifikate mit seinem eigenen Zertifikatsspeicher, auch Zertifikate, die Sie hinzugefügt haben.
- Nextcloud folgt keinen Weiterleitungen. Seine Proxy-Einstellungen gelten.

## Text-Wasserzeichen {#text-watermark}

Die Einstellungen des Agenten zeigen, ob die Art des Servers Text mit einem Wasserzeichen kennzeichnet. Sie warnen, wo sie das nicht tut oder wo es nicht bekannt ist. Benutzer können das Wasserzeichen nicht in ihrem Browser abschalten.

- vLLM kennzeichnet Text nur, wenn sein Betreiber es mit `--watermark-config` gestartet hat. Eine Anfrage kann das nicht einschalten.
- Ollama, LM Studio und llama.cpp fügen kein Text-Wasserzeichen ein.

### Text-Wasserzeichen mit SGLang {#text-watermark-with-sglang}

Ist **Art des Servers** auf SGLang gesetzt, bittet der Agent SGLang bei jeder Anfrage um sein Text-Wasserzeichen. SGLang lehnt ab, wenn es ohne `--enable-watermark` oder ohne Schlüssel gestartet wurde.

Nach einer Ablehnung schickt der Agent dieselbe Anfrage noch einmal, diesmal ohne Bitte um das Wasserzeichen. Diese Antwort hat kein Text-Wasserzeichen. Nach einer Prüfung nennen die Einstellungen des Agenten den fehlenden Schritt.

So schalten Sie das Wasserzeichen ein:

1. Starten Sie SGLang mit `--enable-watermark` und `--watermark-config`.
2. Geben Sie bei `--watermark-config` den Pfad zu einer JSON-Datei an oder das JSON selbst. Darin braucht das Feld `key` 1 bis 16 Hexadezimalziffern.
3. Öffnen Sie **Verwaltungseinstellungen → Zusätzliche Einstellungen → Fadenstack Agent**. Klicken Sie auf **Verbindung prüfen**.

Nimmt SGLang bei der Prüfung die Anfrage an, nennen die Einstellungen keinen fehlenden Schritt mehr. Der Agent bittet bei jeder Anfrage erneut um das Wasserzeichen. Sobald SGLang eingerichtet ist, kommt es also zurück.

**Grenzen:** SGLang 0.5.23 bestätigt nicht, dass eine Antwort das Wasserzeichen trägt. Daher vermerkt der Agent bei einer kopierten Antwort das Wasserzeichen als nicht angewendet, auch wenn SGLang es eingefügt hat.

## Kennzeichnung kopierter Antworten {#marks-on-copied-answers}

Mit einem eigenen KI-Dienst wird eine Antwort, die ein Benutzer aus dem Panel kopiert, als KI-generiert gekennzeichnet. Das kopierte HTML trägt die ID eines signierten Nachweises. Reiner Text hat keinen Platz für eine Kennzeichnung und bleibt, wie er ist.

Der Browser des Benutzers signiert den Nachweis, mit einem Schlüssel, den er bei der ersten Nutzung erzeugt. Weder Nextcloud noch ein Fadenstack-Server signiert ihn.

??? info "Mehr zum Schlüssel und zu den Nachweisen"
    Der Browser hat einen Schlüssel pro Browserprofil, Nextcloud-Adresse und Nextcloud-Benutzer. Nach dem Löschen der Website-Daten entsteht ein neuer Schlüssel. Das gilt auch für einen anderen Browser, einen anderen Computer oder ein privates Fenster. Frühere Kennzeichnungen lassen sich weiter prüfen, weil jede ihren eigenen öffentlichen Schlüssel trägt. Mit dem neuen Schlüssel lassen sie sich aber nicht verbinden.

    Der Browser speichert die signierten Nachweise und ein Protokoll mit höchstens 2.000 Einträgen, ohne Inhalte. Das Entfernen der Daten unter **Ihre Daten in diesem Browser** löscht beides und den Schlüssel. Die nächste Kopie erzeugt einen neuen Schlüssel.

    Schlägt das Signieren fehl, zeigt das Panel die Antwort trotzdem als KI-generiert und bietet die Kopie an. Eine Kopie ohne Kennzeichnung bekommt einen Hinweis im Panel, bis der Benutzer ihn schließt.

### Was eine Kennzeichnung beweist {#what-a-mark-proves}

- Ein Schlüssel, der in diesem Browserprofil für diese Nextcloud-Adresse liegt, hat den Nachweis signiert.
- Der kopierte Text passt noch zum Nachweis.

Jeder kann die Signatur mit dem öffentlichen Schlüssel prüfen, den die Kennzeichnung trägt.

### Was eine Kennzeichnung nicht beweist {#what-a-mark-does-not-prove}

- **Wer signiert hat.** Jedes Skript unter dieser Nextcloud-Adresse in diesem Browserprofil kann den Schlüssel nutzen. Dazu gehören das Panel des Agenten, andere Nextcloud-Apps und Browser-Erweiterungen, die auf die Seite zugreifen können.
- **Woher sie stammt.** Das Zertifikat der Kennzeichnung ist selbst signiert. Sein Name „Fadenstack device signer“ zeigt nicht, woher die Kennzeichnung stammt. Ein Prüfprogramm zeigt den Unterzeichner als unbekannt.
- **Welche Person.** Die Kennzeichnung enthält keine Nextcloud-Benutzer-ID, keinen Namen, keine E-Mail-Adresse und keine Adresse. Ihre Schlüssel-ID ist für jede Kennzeichnung mit diesem Schlüssel gleich.
- **Wann.** Der Nachweis trägt die Zeit der Computeruhr und keinen Zeitstempel.
- **Ein Text-Wasserzeichen.** Ob der KI-Dienst den Text mit einem Wasserzeichen versehen hat, ist eine eigene Frage: siehe [Text-Wasserzeichen](#text-watermark).

## Den Schlüssel oder die App entfernen {#remove-the-key-or-the-app}

Wenn Sie die App ausschalten oder entfernen, löscht sie den Verlauf des Agenten, offene Tickets, die Zugangsdaten für die Workflow-Engine und die Einträge laufender Antworten. Die Einstellungen für den eigenen KI-Dienst bleiben in den App-Einstellungen von Nextcloud, mit der Adresse und dem verschlüsselten Schlüssel. Eine wieder eingeschaltete App arbeitet deshalb sofort wieder.

Um den Schlüssel zu löschen, klicken Sie in den Einstellungen auf **Schlüssel entfernen**, bevor Sie die App entfernen. Oder führen Sie `occ config:app:delete fadenstack_agent shared_ai_key` aus.

## Wenn es nicht funktioniert {#when-it-does-not-work}

| Sie sehen | Was zu tun ist |
|---|---|
| Das Panel meldet: „Der Agent funktioniert unter dieser Nextcloud-Adresse nicht, weil sie kein HTTPS verwendet. Bitten Sie Ihre Administration, HTTPS für Nextcloud einzurichten.“ | Richten Sie HTTPS für Nextcloud ein: siehe [Bevor Sie beginnen](#before-you-start). |
| Das Panel zeigt „Zu viele Anfragen“. | Eine andere Antwort läuft noch: die eigene des Benutzers oder so viele, wie **Antworten gleichzeitig** erlaubt. Versuchen Sie es nach 5 Sekunden erneut. |
| Die Einstellungen bitten Sie, zuerst zu speichern. | Es gibt ungespeicherte Änderungen. Klicken Sie auf **Speichern**. Laden Sie dann die Modelle oder starten Sie die Prüfung. |
| Mit **LM Studio** zeigt die Prüfung keine Kontextlänge. | Nichts. Nextcloud reicht die eigene Modell-API von LM Studio nicht weiter. Chat, Tools und die Modellliste funktionieren wie bei anderen Arten. |
| Die Einstellungen nennen einen fehlenden Schritt für das Text-Wasserzeichen. | Siehe [Text-Wasserzeichen mit SGLang](#text-watermark-with-sglang). |
