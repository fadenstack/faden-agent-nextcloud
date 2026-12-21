# Your own AI

Your Nextcloud administrator chooses which AI the Fadenstack Agent for Nextcloud uses: your organisation's Fadenstack server, or an own AI service. You cannot connect an AI of your own in the agent's panel.

## If you use the agent

With an own AI service:

- Answers come from the service your administrator chose. The panel names that service.
- The agent only reads. It creates, changes, moves and deletes nothing, and it sends no mail or chat message.
- An answer you copy out of the panel is marked as made with AI. See [AI marks](ai-marks.md) and [Marks on copied answers](#marks-on-copied-answers).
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
- Nextcloud itself is opened on HTTPS. On a plain-http Nextcloud address, the panel refuses every question, and **Check the connection** does not run.

??? info "More about HTTPS"
    This is about the address of Nextcloud, not of the AI service. For a test on one computer, the development mode allows http on a localhost address: `occ config:app:set fadenstack_agent development --value=1`. It also turns on features that are not released, so do not use it in production.

## Set up an own AI service

![The agent's settings with Own AI service chosen: Ollama at https://ai.example.internal/v1, the model qwen3:4b, 3 answers at the same time](images/own-ai/own-ai-settings.png)

1. Open **Administration settings → Additional settings → Fadenstack Agent**.
2. Under **Which AI the agent uses**, choose **Own AI service**. The agent switches when you save.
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

People's questions go to your AI service. So do the names of files and folders that the agent finds or lists for them. The same goes for the file contents, mails, chats, calendar entries, contacts and tasks it reads for them. Each question also carries the person's time zone and local time.

Name the service in your organisation's privacy policy.

## The agent only reads

Changes, sending, undo and the experimental apps need a Fadenstack server.

| Feature | Fadenstack server | Own AI service (set by your administrator) |
|---|---|---|
| Find and read files; read Calendar, Tasks, Contacts, Mail and Talk if turned on | Yes | Yes |
| Create or replace `.md` and `.txt` files | Yes | No |
| Create, change or delete events, tasks and contacts; save mail drafts | If writing is turned on | No |
| Send mail drafts or post in Talk with **Send for me (preview)** | If your administrator allows sending | No |
| Undo and redo | If the history is on | No |
| [Experimental apps](experimental-apps.md), for testing only | If **Experimental: development mode** is on | No |
| AI marks | On what the agent writes and on copied answers, signed by the server | Only on copied answers, if the browser can sign them |
| Rules from your organisation: tool modes, time-limited permissions, turning the agent off for everyone | Yes | No. Your administrator can turn the agent off in Nextcloud. |
| Personal data masked before the model sees it | If your organisation turns it on | No. Nextcloud passes it on unchanged. |
| Records of requests, tool calls and approvals | Yes | No Fadenstack records. Nextcloud's log gets no content. The service's operator decides what it keeps. |

## Limits

- Each person has one running answer at a time. All people together have as many as **Answers at the same time** allows: 3 by default, at most 50.
- Each running answer keeps one PHP worker busy. Keep **Answers at the same time** well below PHP-FPM's `pm.max_children`.
- A request may have 8 MiB and an answer 32 MiB. An answer ends after 10 minutes.
- Stopping an answer ends it in Nextcloud and ends the request to the service.

## Addresses

- Addresses use https by default.
- Plain http needs **Allow plain http**. It then goes only to the computer Nextcloud runs on or, with local addresses allowed, to the local network.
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

With an own AI service, an answer a person copies out of the panel is marked as made with AI. The copied HTML carries the id of a signed record. Plain text has no place for a mark and stays as it is.

The person's browser signs the record, with a key it makes on first use. Neither Nextcloud nor a Fadenstack server signs it.

??? info "More about the key and the records"
    The browser keeps one key per browser profile, Nextcloud address and Nextcloud user. Clearing the site's data, another browser, another computer or a private window means a new key on first use.

    The browser keeps the signed records and a log of at most 2,000 entries, without content. Removing the data under **Your data in this browser** deletes them and the key. After that, no one can check earlier marks against their records. The next copy makes a new key.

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
| The panel says: "The agent does not work on this Nextcloud address because it does not use HTTPS. Ask your administrator to set up HTTPS for Nextcloud." | Set up HTTPS for Nextcloud: see [Before you start](#before-you-start). |
| The panel shows "Too many requests". | Another answer is still running: the person's own, or as many as **Answers at the same time** allows. Try again after 5 seconds. |
| The settings ask you to save first. | You have unsaved changes. Click **Save**, then load the models or run the check. |
| With **LM Studio**, the check shows no context length. | Nothing to do. Nextcloud does not pass LM Studio's own model API. Chat, tools and the model list work as with other kinds. |
| The settings name a missing step for the text watermark. | See [Text watermark with SGLang](#text-watermark-with-sglang). |
