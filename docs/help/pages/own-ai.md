# Your own AI

Your Nextcloud administrator chooses which AI the Fadenstack Agent for Nextcloud uses: your organisation's Fadenstack server, or an own AI service. You cannot connect an AI of your own in the agent's panel.

## If you use the agent

With an own AI service:

- Answers come from the service your administrator chose. The panel names that service.
- The agent only reads. It creates, changes, moves and deletes nothing, and it sends no mail or chat message.
- An answer you copy with the panel's copy button is marked as made with AI. Text you select and copy yourself is not. See [AI marks](ai-marks.md) and [Marks on copied answers](#marks-on-copied-answers).
- You can remove the records of these marks and their key under **Your data in this browser**, in the panel's settings. See [Your data](your-data.md#your-data-in-this-browser).

Fadenstack's other agents can work with an AI of your own: the browser agent, the Office add-ins and the desktop app. See [The browser agent](../../use/browser-agent.md) and [The Office add-ins](../../use/office-add-ins.md).

## What an own AI service is

This part and all that follows are for Nextcloud administrators.

An own AI service is an OpenAI-compatible AI service that you run or rent. The agent then works without a Fadenstack server.

- People's browsers talk only to Nextcloud. Nextcloud sends each request to the service and passes the answer back as it arrives.
- Nextcloud stores the API key encrypted, with its own encryption. It does not show the key again, not even to administrators. Browsers do not get it.
- Only an administrator can change the address, the key or the model. Every request uses the saved model.

The **Kind of server** can be OpenAI-compatible (other), OpenAI, Azure OpenAI, Ollama, LM Studio, vLLM, SGLang, llama.cpp, LiteLLM, OpenRouter or Mistral. It decides the details of each request.

## Before you start

- You are a Nextcloud administrator.
- You have an OpenAI-compatible AI service and its address.
- By default, Ollama can only be reached from its own computer. For Ollama on another computer, or Nextcloud in a container, set `OLLAMA_HOST`, for example to `0.0.0.0:11434`.
- If you open Ollama to the network this way, limit who can reach it. Keep it off the internet unless a sign-in protects it.
- Nextcloud itself is opened on HTTPS. On a plain-http Nextcloud address, the panel does not work, and **Check the connection** does not run.

??? info "More about HTTPS"
    This is about the address of Nextcloud, not of the AI service. For a test on one computer, the development mode allows http on a localhost address: `occ config:app:set fadenstack_agent development --value=1`. It also turns on features that are not released, so do not use it in production.

## Set up an own AI service

![The agent's settings with Own AI service chosen: Ollama at https://ai.example.internal/v1, the model qwen3:4b, 3 answers at the same time](images/own-ai/own-ai-settings.png)

1. Open **Administration settings → Additional settings → Fadenstack Agent**.
2. Under **Which AI the agent uses**, choose **Own AI service**. The agent switches when you save. If **Enable integration** is already on, turn it off first. Then you can save before you choose a model.
3. Enter the **AI service address** and choose the **Kind of server**. The address is OpenAI-compatible and usually ends in `/v1`.
4. Enter the **API key** if the service needs one.
5. Set **Answers at the same time**. Turn on **Allow local addresses** or **Allow plain http** if your service needs it: see [Addresses](#addresses).
6. Click **Save**, then **Load models**. Choose a model under **Models on the service**. It appears in **Model**. A name you type in **Model** yourself overrides the list. Click **Save** again.
7. Click **Check the connection**. Read the results and the note on the text watermark.
   ![The check's result for Ollama: a warning that it adds no text watermark, three results, and "The connection works."](images/own-ai/own-ai-check.png)
8. Turn on **Enable integration** and click **Save**.

People see the change after they reload their open Nextcloud pages.

??? info "More about the check"
    The check shows tool use, pictures and problems, and for Ollama, vLLM and SGLang also the context length. The panel uses its result. Saving a new address, model or kind deletes the result, so run the check again after such a change. You can load models and run the check before **Enable integration** is on.

??? info "Example: OpenRouter"
    OpenRouter is an example here, not a recommendation. Some services, such as OpenRouter, pass each request on to the provider of the chosen model. That provider then gets the same data as the service: see [What goes to the service](#what-goes-to-the-service). Name that provider in your organisation's privacy policy too, and check where it processes data.

    ![The agent's settings with Own AI service chosen: OpenRouter at https://openrouter.ai/api/v1, the model qwen/qwen3-14b, 3 answers at the same time](images/own-ai/own-ai-settings-openrouter.png)

    ![The check's result for OpenRouter: a warning that it is not known whether text gets a watermark, two results, and "The connection works."](images/own-ai/own-ai-check-openrouter.png)

## What goes to the service

People's questions go to your AI service. So do the names of files and folders that the agent finds or lists for them. The same goes for the file contents, mails, chats, calendar entries, contacts and tasks it reads for them. It also goes for what the agent reads in Notes, Deck, Bookmarks, Forms, Tables and Collectives: see [Apps it only reads](what-it-can-do.md#read-apps). Each question also carries the person's time zone and local time.

Name the service in your organisation's privacy policy.

## What works in which app {#the-agent-only-reads}

With an own AI service, set up by your administrator, the agent only reads. Changes, sending, undo and the experimental apps need a Fadenstack server. The numbers lead to the notes.

<div class="fs-compare" markdown>
<table>
<thead>
<tr><th scope="col" rowspan="2">App</th><th scope="colgroup" colspan="2">Read</th><th scope="colgroup" colspan="2">Change or send</th></tr>
<tr><th scope="col">With server</th><th scope="col">Own AI</th><th scope="col">With server</th><th scope="col">Own AI</th></tr>
</thead>
<tbody>
<tr><th scope="row">Files</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-1" aria-label="Note 1">1</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-1" aria-label="Note 1">1</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-5" aria-label="Note 5">5</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-8" aria-label="Note 8">8</a></td></tr>
<tr><th scope="row">Calendar</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-4" aria-label="Note 4">4</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-8" aria-label="Note 8">8</a></td></tr>
<tr><th scope="row">Tasks</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-4" aria-label="Note 4">4</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-8" aria-label="Note 8">8</a></td></tr>
<tr><th scope="row">Contacts</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-4" aria-label="Note 4">4</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-8" aria-label="Note 8">8</a></td></tr>
<tr><th scope="row">Mail</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-6" aria-label="Note 6">6</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-8" aria-label="Note 8">8</a></td></tr>
<tr><th scope="row">Talk</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-2" aria-label="Note 2">2</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-6" aria-label="Note 6">6</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-8" aria-label="Note 8">8</a></td></tr>
<tr><th scope="row">Notes</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td></tr>
<tr><th scope="row">Deck</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td></tr>
<tr><th scope="row">Bookmarks</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td></tr>
<tr><th scope="row">Forms</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td></tr>
<tr><th scope="row">Tables</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td></tr>
<tr><th scope="row">Collectives</th><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-3" aria-label="Note 3">3</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-7" aria-label="Note 7">7</a></td></tr>
<tr><th scope="row">Whiteboard</th><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td></tr>
<tr><th scope="row">Flow</th><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td></tr>
<tr><th scope="row">Windmill</th><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td></tr>
<tr><th scope="row">n8n</th><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td><td><span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-9" aria-label="Note 9">9</a></td></tr>
</tbody>
</table>
</div>

| Function | With server | Own AI |
|---|---|---|
| Undo and redo | <span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-10" aria-label="Note 10">10</a> | <span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-8" aria-label="Note 8">8</a> |
| AI mark on copied answers | <span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-11" aria-label="Note 11">11</a> | <span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-12" aria-label="Note 12">12</a> |
| AI mark on what the agent writes | <span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-11" aria-label="Note 11">11</a> | <span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-8" aria-label="Note 8">8</a> |
| Rules from your organisation | <span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-13" aria-label="Note 13">13</a> | <span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-13" aria-label="Note 13">13</a> |
| Personal data masked before the model sees it | <span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-14" aria-label="Note 14">14</a> | <span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-14" aria-label="Note 14">14</a> |
| Records of requests, tool calls and approvals | <span class="fs-yes" role="img" aria-label="Yes">✓</span> <a href="#note-15" aria-label="Note 15">15</a> | <span class="fs-no" role="img" aria-label="No">✗</span> <a href="#note-15" aria-label="Note 15">15</a> |

| No. | Note |
|---|---|
| <span id="note-1">1</span> | Finds files, and reads text, Markdown, CSV and JSON files and PDFs with text in them. One file or folder per message. The search in file contents needs Nextcloud's full-text index. |
| <span id="note-2">2</span> | If your administrator turned the app on. Only the calendars, address books, mail accounts and conversations your administrator named. |
| <span id="note-3">3</span> | If your administrator turned the app on, on Nextcloud 32 to 35. See [Apps it only reads](what-it-can-do.md#read-apps). |
| <span id="note-4">4</span> | Creates, changes or deletes events, tasks and contacts, if your administrator allows changes. Each change waits for your **Allow**. |
| <span id="note-5">5</span> | Creates and replaces `.md` and `.txt` files. Each change waits for your **Allow**. |
| <span id="note-6">6</span> | Saves mail drafts, if your administrator allows changes. Sending mail and posting in Talk need **Send for me (preview)**, which your administrator must allow. Each one waits for your **Allow**. |
| <span id="note-7">7</span> | The agent only reads in this app, also with a Fadenstack server. |
| <span id="note-8">8</span> | Needs a Fadenstack server. With an own AI service, the agent only reads. |
| <span id="note-9">9</span> | Experimental, for testing only. Needs a Fadenstack server and **Experimental: development mode**. See [Test the experimental apps](experimental-apps.md). |
| <span id="note-10">10</span> | If your administrator turned on the history. Only for updates of text files. |
| <span id="note-11">11</span> | Signed by the server, if marking is set up there. Otherwise a copied answer goes without a mark, and the panel says so. |
| <span id="note-12">12</span> | If the browser can sign it. Otherwise the panel says that the copy has no mark. |
| <span id="note-13">13</span> | With a server: tool modes, time-limited permissions, and turning the agent off for everyone. With an own AI service, your administrator can turn the agent off in Nextcloud. |
| <span id="note-14">14</span> | With a server, if your organisation turns it on. With an own AI service, Nextcloud passes personal data on unchanged. |
| <span id="note-15">15</span> | With a server, your organisation sets how long records are kept. With an own AI service there are no Fadenstack records. Nextcloud's log gets no content. The service's operator decides what it keeps. |

## Limits

- Each person has one running answer at a time. All people together have as many as **Answers at the same time** allows: 3 by default, at most 50.
- Each running answer keeps one PHP worker busy. Keep **Answers at the same time** well below PHP-FPM's `pm.max_children`.
- A request may have 8 MiB and an answer 32 MiB. An answer ends after 10 minutes.
- Stopping an answer ends it in Nextcloud and ends the request to the service.

## Addresses

- Addresses use https by default.
- Plain http needs **Allow plain http**. It then goes only to the computer Nextcloud runs on or, with local addresses allowed, to the local network.
- Plain http is not encrypted. Use it only in a network you trust.
- Local and private addresses need **Allow local addresses**, unless Nextcloud's own `allow_local_remote_servers` allows them.
- Nextcloud checks certificates with its own certificate store, including certificates you added.
- Nextcloud does not follow redirects. Its proxy settings apply.

## Text watermark

The agent's settings say whether the kind of server marks text with a watermark. They warn where it does not, or where that is not known. People cannot turn the watermark off from their browser.

- vLLM marks text only when its operator started it with `--watermark-config`. A request cannot turn it on.
- Ollama, LM Studio and llama.cpp add no text watermark.

### Text watermark with SGLang

If **Kind of server** is SGLang, the agent asks SGLang for its text watermark with every request. SGLang refuses if it was started without `--enable-watermark`, or without a key.

After a refusal, the agent sends the same request once more, this time without asking for the watermark. That answer has no text watermark. After a check, the agent's settings name the missing step.

To turn the watermark on:

1. Start SGLang with `--enable-watermark` and `--watermark-config`.
2. For `--watermark-config`, give a JSON file path or inline JSON. Its `key` field needs 1 to 16 hexadecimal digits.
3. Open **Administration settings → Additional settings → Fadenstack Agent**. Click **Check the connection**.

If SGLang takes the request during the check, the settings no longer name a missing step. The agent asks for the watermark with every request, so it comes back once SGLang is set up.

**Where it stops:** SGLang 0.5.23 does not confirm that an answer carries the watermark. So the agent records the watermark of a copied answer as not applied, even when SGLang added it.

## Marks on copied answers

With an own AI service, an answer a person copies with the panel's copy button is marked as made with AI. The copied HTML carries the id of a signed record. A copy made by hand, for example with Ctrl+C, carries no mark. Plain text has no place for a mark and stays as it is.

The person's browser signs the record, with a key it makes on first use. Neither Nextcloud nor a Fadenstack server signs it.

??? info "More about the key and the records"
    The browser keeps one key per browser profile, Nextcloud address and Nextcloud user. Clearing the site's data, another browser, another computer or a private window means a new key on first use.

    The browser keeps the signed records and a log of at most 2,000 entries, without content. Removing the data under **Your data in this browser** deletes them and the key. After that, no one can check earlier marks against their records.

    If signing fails, the answer is still shown as made with AI, and the copy is still offered. A copy without its mark gets a note in the panel until the person closes it.

### What a mark shows {#what-a-mark-proves}

- The copy is labelled as made with AI, in a form that programs can read.
- It names the id of a record that the browser signed.

Someone who receives the copied text cannot check the signature. The mark carries only the record's id, and the record stays in the browser that signed it. The panel offers no check either.

### What a mark does not prove

- **Who signed.** Any script on that Nextcloud address in that browser profile can use the key. These include the agent's panel, other Nextcloud apps, and browser extensions that can access the page.
- **Where it came from.** The record's certificate is self-signed. Its name, "Fadenstack device signer", does not show where the record came from.
- **Which person.** The mark and its record carry no Nextcloud user id, name, e-mail or address.
- **When.** The record carries the computer's clock and no time-stamp.
- **A text watermark.** Whether the AI service watermarked the text is a separate question: see [Text watermark](#text-watermark).

## Remove the key, or the app

Switching the app off or removing it erases the agent history, open tickets, workflow-engine credentials and the entries for running answers. The own-AI settings stay in Nextcloud's app settings, with the address and the encrypted key. So a re-enabled app works again at once.

To delete the key, click **Remove key** in the settings before you remove the app. Or run `occ config:app:delete fadenstack_agent shared_ai_key`.

## When it does not work

| You see | What to do |
|---|---|
| The panel says "Something went wrong. Try again.", and the address of Nextcloud starts with `http://`. | Trying again does not help. Set up HTTPS for Nextcloud: see [Before you start](#before-you-start). |
| The panel says: "The agent does not work on this Nextcloud address because it does not use HTTPS. Ask your administrator to set up HTTPS for Nextcloud." | Set up HTTPS for Nextcloud: see [Before you start](#before-you-start). |
| The panel shows "Too many requests". | Another answer is still running: the person's own, or as many as **Answers at the same time** allows. Try again after 5 seconds. |
| The settings ask you to save first. | You have unsaved changes. Click **Save**, then load the models or run the check. |
| The settings say "Choose a model before you turn on the integration." | Load the models, choose one and click **Save**. Then turn on **Enable integration**. |
| With **LM Studio**, the check shows no context length. | Nothing to do. Nextcloud does not pass LM Studio's own model API. Chat, tools and the model list work as with other kinds. |
| The settings name a missing step for the text watermark. | See [Text watermark with SGLang](#text-watermark-with-sglang). |
