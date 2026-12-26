# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

From the 0.2 preview, every release has a **Data fields** section. It lists each
value the app stores, sends or writes into your content that was added, changed or
removed, so an organisation can keep its works agreement and records of processing
current. "Works agreement? Yes" marks a field that records what a person did (which
tool the agent ran for them, what they approved, when), wherever it is kept; a
field that reaches the organisation's server; or a changed default or purpose. The
flag is information for the organisation; whether a works agreement is needed stays
with it.

## [0.3.1] - 2026-12-27

Nextcloud app 0.3.1 updates the Fadenstack TypeScript SDK to 0.3.5, with these fixes.

### Security fixes

None.

### New

None.

### Fixed

- After Stop, the next request keeps the question and the text so far. The stopped turn's tool calls and results are
  left out. Before, the whole turn was dropped.
- "Stop everything" now counts a message not yet sent as a stopped chat. The line says "Stopped 1 chat." instead of
  "Nothing was running." The text still goes back into the message box.
- A note or refusal after copying an answer or downloading a table as CSV now stays until the person closes it or acts
  again. It has a new **Close** button.
- With an own AI service, a 404 answer now gets its own message. The service may no longer offer the model, or the
  address may be wrong.
- An exported chat now has a line under a stopped or failed turn.
- With an own AI service, thinking levels on vLLM, SGLang and llama.cpp now also send `reasoning_effort`, for models
  that read it, such as gpt-oss.

### Data fields

| Change | Field | Where | Mode | Purpose | Default and who can switch it | Retention | Works agreement? |
|---|---|---|---|---|---|---|---|
| Changed | After Stop, the stopped turn's question and the answer text so far, with a fixed app note that the person stopped it. They now go to the AI in the next request. The turn's tool calls and results stay out. A failed turn stays out whole | The request to the Fadenstack server (G) or the own AI service (O) | G, O | Answer the person | On; no switch | As row 1 of 0.3.0 | Yes: more of the chat reaches the AI, with a note that the person stopped it |
| Added | The thinking level the person picks, as `reasoning_effort` `low`, `medium` or `high`. Off sends no level. Only for vLLM, SGLang and llama.cpp | The request to the own AI service, passed on by the Nextcloud server | O | Pass on the person's thinking level | On; the person picks the level | As the organisation agrees with the service. Nextcloud keeps no copy | No: it only sets how much the AI thinks |
| Added | In an exported chat, the status line under a stopped or failed turn | The file the person saves | G, O | Show which turns were stopped or failed | On; no switch | As long as the person keeps the file | Yes: it shows that a person stopped an answer |

### Known limitations

- For models that ignore `reasoning_effort`, such as Qwen3, the thinking levels **Low**, **Medium** and **High** only
  turn thinking on. With a Fadenstack server, the server's AI engine decides too.
- The other known limitations of 0.3.0 still hold.

Report a vulnerability to security@fadenstack.com, never in a public issue. Help:
<https://fadenstack.com/support/> (German: <https://fadenstack.com/de/support/>).

## [0.3.0] - 2026-12-25

Nextcloud app 0.3.0 lets the agent also read Notes, Deck, Bookmarks, Forms, Tables and Collectives, when an
administrator turns them on.

### Security fixes

- **Content sent again without new checks (affects 0.2.0-beta.1 to 0.2.0, low severity, CVSS 3.1 base score 3.1).**
  A chat could lose its list of what it had read. It then sent its earlier text to the AI service again, without
  checking access, download settings, protection classes or policy again. That service had already received it.
- **Approved changes not checked again (affects 0.2.0-beta.1 to 0.2.0, low severity, CVSS 3.1 base score 2.6).** This
  needs a Fadenstack server and a policy that lets normal but not protected content into shared folders. If
  the destination folder was shared more widely while the card waited, text from a protected file could be written
  there.
- **Another user's settings could be reset (affects 0.2.0-beta.1 to 0.2.0, low severity, CVSS 3.1 base score 3.6).**
  It took IDs like `anna` and `anna.berg`, in one browser profile on one address. "Remove my data" by `anna` also
  removed `anna.berg`'s panel language and AI-mark notice switch. So did the Fadenstack sign-in record. Nothing else
  was lost.
- **Crafted text could stop the browser tab for seconds (affects 0.2.0-beta.1 to 0.2.0, low severity, CVSS 3.1 base
  score 3.1).** The cause was the Fadenstack SDK's text handling. Such text could come, for example, from a copied AI
  answer or one the agent writes. The server, other tabs and other people were not affected.
- **Characters that hide text are removed from file names before the AI reads them (affects 0.2.0-beta.1 to 0.2.0, low
  severity, CVSS 3.1 base score 3.5).** This covers included files and the note after a change. Before, the AI saw text the person
  could not. The SDK's longer list now cleans text from files and tools.
- **"Stop everything" now also stops a message you sent that has not gone out yet (affects 0.2.0-beta.1 to 0.2.0,
  low severity).** Its text goes back into the message box. Before, such a message could still go out.

### New

- The agent can now read in these apps, on Nextcloud 32 to 35, with a Fadenstack server and with an own AI service.
  It creates, changes, sends and deletes nothing in them.
  - **Notes** (5.0.2 or later 5.0, and from 6.1.0): the 50 notes changed last, a search in titles or a category, and
    a note's text. Notes that others share in the Notes folder are included.
  - **Deck** (1.16.9, 1.17.8, 1.18.7 or 1.19.0, or later in the same line): the boards the app lists for the person
    and their lists. Of a board or of one list, up to 50 cards, and a card's text.
  - **Bookmarks** (from 16.2.8 in 16.2 and from 17.0.0 in 17.0): 50 at a time, with title, address, tags and
    date added. Bookmarks in shared folders are included. The agent does not open the pages.
  - **Forms** (from 5.3.11): the person's forms, those shared with them and listed forms open to everyone, with their
    questions and options. Not the answers.
  - **Tables** (1.0.10 or later 1.0, and from 2.4.0): the tables listed for the person, their columns and up to
    100 rows at a time.
  - **Collectives** (from 4.7.1): the person's collectives, the 100 pages changed last or a search in the titles, and
    a page's text.

  "From" means up to the next major version. Not on Nextcloud 31.
- The update switches the new apps off, also when development mode had turned them on. An administrator turns each
  on under **Other Nextcloud apps**.
- A rule that limits the agent to one folder in Files does not limit Notes or Collectives. Each app has its own switch.
- With a Fadenstack server, import the agent definition again. It now has 41 tools, 35 before.
- The agent asks each app with the person's own session. So it sees no more than the person can open.
- With rules for protected content, the agent leaves out protected notes and pages, titles included. A full list
  says how many it left out; a search does not.
- A search in Notes or Collectives looks at the titles. At least half of the words must be there. If nothing fits,
  the AI gets the 20 entries changed last and is told so.

### Fixed

- A chat now goes on when something it read changes in Talk, Mail, Calendar, Tasks or Contacts. The old text is left
  out, and the AI is told which app to read again.
- The old text of an edited or deleted file no longer goes to the AI. The AI is told that the file changed or was
  deleted.
- In a busy Talk room, the first question no longer breaks off.
- When a chat must stop, the panel now says why and that a new chat helps, in five languages.
- When one Nextcloud app fails, the agent's tools for the other apps go on working.
- Mail now works on a Nextcloud whose web addresses contain `index.php`.
- Mail's search no longer needs the exact phrase. At least half of the words must be in the subject, preview or
  sender.
- A Mail search still looks only at the latest 20 mails of one mailbox. If none fits, the AI now gets those 20 with a
  note.
- Searching file contents now works where Nextcloud has a full-text index. In 0.2.0-beta.1 to 0.2.0, it ended with an
  error. It finds files, not passages. The agent then reads a file to show its text.
- A file search or folder list now goes on when it finds a file shared with **Allow download and sync** off. The agent
  sees the file's name and details, not its contents.
- A file search or folder list leaves out a file in a protected folder and says that its answer is partial.
- The hint above the text field now promises only what the agent may do there.
- A chat now stays when one of the panel's checks of Nextcloud gets no answer. After five minutes, it is hidden until
  Nextcloud answers again. In 0.2.0 it ended with "Network Error".
- With a Fadenstack server, an answer or chat is no longer copied or exported without its AI mark when marking fails.
  The panel says so. Try again later. In 0.2.0 it went without a word.
- If marking is switched off on the Fadenstack server, or was never set up, a copied answer or exported chat now comes
  with a note. In 0.2.0 it went without a word.
- An answer that breaks off now says "The answer broke off. Try again." That covers an AI service that ends early
  without a sign or stops at its length limit.
- If an answer breaks off during a tool call, the agent no longer runs that call.
- The agent's instructions now say which tool reads what and how to get an ID. Smaller models choose the right app
  more often. With a Fadenstack server, this needs the new agent definition.
- On the first set-up of an own AI service, an administrator can now save the address and load the models before
  choosing one. In 0.2.0, saving asked for a model name first.

### Data fields

| Change | Field | Where | Mode | Purpose | Default and who can switch it | Retention | Works agreement? |
|---|---|---|---|---|---|---|---|
| Added | What the agent reads in Notes, Deck, Bookmarks, Forms, Tables and Collectives. Notes: titles, categories, dates changed, favourite marks and a note's text. Deck: titles of boards, lists and cards, due dates, done and labels, and a card's description. Also the names of the people assigned, as Deck shows them (for some, the user name). Bookmarks: titles, addresses without a user name and password written in them, tags and dates added. Forms: titles, state, end dates, questions, their type and options; never answers or their number. Tables: columns and rows, with people and groups by the name Tables shows (for some people, the user name). Collectives: names, page titles, parent pages and dates changed, and a page's text. Notes and pages in a folder with protected data are left out, titles included | The request to the organisation's Fadenstack server and its model (G), or to its own AI service (O) | G, O | Answer the person | Off after the update; an administrator turns each app on | G: not kept by the app, and not in a chat on the server (the chat stays in the page). The server's request traces can hold it only if the organisation records traces with content. O: as the organisation agrees with the service. Nextcloud keeps no copy | Yes: it holds other people's names and what they wrote, such as card descriptions and table rows |
| Changed | The administrator's app switches (`provider_policy`) now also hold a read switch for each of Notes, Deck, Bookmarks, Forms, Tables and Collectives. For Deck, Tables and Collectives they can also hold a list of board, table or collective IDs. Changes stay off for these six | App config on the Nextcloud server | G, O | Decide which apps and items the agent reads | Off: the update switches the six apps off once, also where they were set with occ before. An administrator switches them on the settings page | Kept when the app is switched off or removed, as `ai_mode` | Yes: it decides which content the agent reads |
| Changed | Text the agent read earlier in the chat, from a file or app item that changed or was deleted since. It is left out when the chat goes to the AI again. A note says which app to read again, or that a file was deleted. The note names no file | The request to the Fadenstack server (G) or the own AI service (O) | G, O | Send no outdated text | On; no switch | Not sent, so not kept | Yes: what reaches the AI changes (it gets less) |
| Changed | Names and details of a file shared without download permission. A file name search, a folder list or a folder overview can find it. They are now listed, and the answer goes on; in 0.2.0 the answer ended. The file's contents stay unread. A file in a folder whose class the rules do not allow is left out | The request to the Fadenstack server (G) or the own AI service (O) | G, O | Give a complete list | On; no switch | As row 1 | Yes: names and details of such files now reach the AI |
| Changed | Talk: the agent reads nothing new. The privacy policy now names all it has read since 0.2.0. These are the conversation's token and settings, and the user IDs and kind of account of members and senders. The 0.2.0 policy named only member names and messages | As in 0.2.0 | G, O | Name every field read | As in 0.2.0 | As in 0.2.0 | As in 0.2.0: nothing new is read |
| Changed | Mail: when a search finds nothing, the latest 20 mails of that mailbox. They have the same fields as the list without a search. A note asks the AI to choose one by subject and sender. In 0.2.0 the AI got an empty list | The request to the Fadenstack server (G) or the own AI service (O) | G, O | Answer the person | Always on when an administrator has turned Mail on; no switch | As row 1 | Yes: mails that do not match the search now reach the AI |
| Changed | Names and details of files whose contents match a search in Nextcloud's full-text index. Only files whose contents the agent may read are listed. No text from the index is sent; the agent reads a file to show its text. In 0.2.0 every such search ended with an error, and the AI got no files | The request to the Fadenstack server (G) or the own AI service (O) | G, O | Answer the person | On where the administrator has set up Nextcloud's full-text search; no switch in this app | As row 1 | Yes: names and details of files that match a content search now reach the AI |

### Known limitations

These are the known limits of Nextcloud app 0.3.0, in both modes unless a line says otherwise. One more, found by the fault tests,
is on the [known limitations](docs/known-limitations.md) page.

- If the AI service runs on vLLM, SGLang or llama.cpp, the thinking levels **Low**, **Medium** and **High** all only turn thinking on. They do not change how long the model thinks.
- With an own AI service, a model such as qwen3:4b on Ollama sometimes writes its reasoning into the answer. The panel
  then shows that reasoning as answer text.
- With an own AI service, a person cannot connect an AI of their own, such as their own Ollama.
- With an own AI service, someone who receives a copied answer cannot check the mark's signature, and the panel offers
  no check. The record holds the computer's clock time; nothing carries a time-stamp.
- With an own AI service, **Stop** can take up to about 5 seconds to end an answer while the service sends nothing.
- **Check the connection** shows a context length only for Ollama, vLLM and SGLang.
- A model can still be misled by text it reads. Its answer can then be wrong or carry a misleading link. With a
  Fadenstack server, read each card before you allow a change.
- The data mark does not cover every name. The name of a file you include stands outside it, and the agent's own
  receipt for a change can repeat a name.
- A model can write a call to a tool as text, for example `[Tool call of nc_tasks_create with {...}]`, instead of
  making the call. Nothing is changed then; ask again.
- A file shared with you with download turned off ("Allow download and sync" unticked) is metadata only for the agent.
  It sees the file's name and details, not its contents.
- A PDF that takes longer than 10 seconds to read is not read.
- The agent works in Mail and Talk only with the versions listed under Fixed in 0.2.0-beta.3. On Nextcloud 32 that is
  Mail only, and on Nextcloud 31 neither app.
- With a later release line of Mail or Talk, the agent has no tools for that app until a Fadenstack Agent release
  supports it.
- Talk: the agent cannot list conversations or find one by its name. It does not know which one is open either.
  Paste the conversation's link.
- Some editors drop the AI mark of a copied answer when you paste it. The Help's "AI marks" page lists the ones tested.
- Only a copy made with one of the panel's copy buttons carries the AI mark. Text you select and copy yourself, for
  example with Ctrl+C, carries none. Plain text and code carry no mark either.
- Some messages can be in English. They come from the Nextcloud server's side of the app, or they are error texts of
  the Fadenstack server or an own AI service.
- With a Fadenstack server, the bar shown above an app when the agent changes something there is in English only,
  with its button and messages.
- **Experimental: development mode** is off by default and for testing only. In both modes, it allows HTTP on
  localhost.
- With a Fadenstack server, development mode unlocks untested tools: for Whiteboard, Flow, Windmill, n8n, and file
  actions such as moving or sharing. With an own AI service, those stay off.
- Deck: a list with more than 50 cards cannot be read to the end.
- Forms: of a very long form, over 50,000 characters, the agent reads only the first questions.
- Tables: a view that is shared on its own is not read. A single cell over 50,000 characters is cut.
- With a Fadenstack server, the agent saves no files in a chat whose file search found a file with download turned
  off. Start a new chat to save.
- The limits of the beta versions, as they stood then: [known limitations](docs/known-limitations.md).

Report a vulnerability to security@fadenstack.com, never in a public issue. Help:
<https://fadenstack.com/support/> (German: <https://fadenstack.com/de/support/>).

## [0.2.0] - 2026-12-21

The first stable release, on the App Store's stable channel. An administrator can now run the agent with the
organisation's own AI service instead of a Fadenstack server. With an own AI service, the agent only reads.
Update from 0.2.0-beta.3.

### Security fixes

- **What the agent reads stays marked as data (affects 0.2.0-beta.3, low severity).** Text the agent reads
  from your apps now stays inside its data mark when a long result is cut or read in parts. The app now uses the
  Fadenstack SDK 0.3.3.
- **Errors in Nextcloud's log (affects 0.2.0-beta.1 to 0.2.0-beta.3, low severity).** Five warnings no longer write the whole
  error into Nextcloud's log, only a fixed text and the kind of error. They come from the guarded Files action, sharing
  and the AI mark's metadata.
- **Deleted accounts (affects 0.2.0-beta.1 to 0.2.0-beta.3, low severity).** If erasing a deleted account's agent history
  fails, Nextcloud now tries again every hour until it succeeds. If Nextcloud cannot queue that retry, the history
  still expires as usual: its content after 7 days, and the rest 30 days after that. The warning names only the kind of error.
- **Sign out with a Fadenstack server (affects 0.2.0-beta.1 to 0.2.0-beta.3, low severity).** **Sign out** in
  the panel now ends this device's sign-in on the Fadenstack server, also when the page closes or reloads right away.

### New

- **Own AI service.** On the settings page, an administrator picks **Fadenstack server** or **Own AI service**. With an
  own AI service, the agent uses an OpenAI-compatible service that your organisation runs or rents.
- With an own AI service, the agent only reads. It creates, changes, moves and deletes nothing, and sends no mail or
  chat message. Writing stays with a Fadenstack server.
- With an own AI service, people's questions and chat history go to that service. So do their time zone and local
  time, and what the agent reads for them. Name the service in your organisation's privacy policy.
- With an own AI service, the app's requests from the browser go only to Nextcloud. The service's key stays in
  Nextcloud, encrypted. Nextcloud does not show the key again, not even to administrators.
- You choose from 11 kinds of server, such as Ollama, vLLM, LiteLLM or OpenRouter. The settings page says which kinds
  mark text with a watermark. The agent asks SGLang and vLLM for theirs.
- **Load models** lists the service's models. **Check the connection** tests the service, for example its context length
  and whether the model can use tools.
- With an own AI service, an answer you copy out of the panel as formatted text carries an AI mark. The mark names a
  record that your browser signed and keeps. Plain text stays unchanged.
- With an own AI service, the agent refuses data that an administrator classed as Protected.
- The Help has a new page, **Your own AI**, with a table of what works with each setup, pictures and an example with
  OpenRouter.

### Fixed

- A search in Files now asks for at least 10 results. Before, a small model could ask for 1 result and then say that a
  file did not exist.
- A panel that was open while an administrator changed the agent's settings no longer clears itself every 15 seconds. It asks once, in the person's language,
  to reload the open Nextcloud pages.
- With a Fadenstack server, a Nextcloud write can lose its answer, for example after a time-out. It is now reported as
  not confirmed and is not sent again.
- With a Fadenstack server, a failed call to that server now writes one warning to Nextcloud's log. It names the call
  and the kind of error, and holds no token, address or content. Before, nothing was written.

### Data fields

Compared with 0.2.0-beta.3. Mode G is governed (with a Fadenstack server), mode O is an own AI service.

| Change | Field | Where | Mode | Purpose | Default and who can switch it | Retention | Works agreement? |
|---|---|---|---|---|---|---|---|
| Added | Which AI the agent uses (`ai_mode`) | App config on the Nextcloud server | G, O | Choose a Fadenstack server or an own AI service | A Fadenstack server: no value is stored until an administrator saves the mode, so an update changes nothing; an administrator | Kept when the app is switched off or removed | Yes: it decides whether questions go to an own AI service |
| Added | The own AI service's address, kind of server and model. How many answers may run at the same time (1 to 50). The switches for local addresses and plain http. The last check's result, without the model list and address (`shared_ai_*`) | App config on the Nextcloud server | O | Reach the service and limit the load | 3 answers at the same time; both switches off; an administrator | Kept when the app is switched off or removed | Yes: the address names who receives them |
| Added | The service's API key (`shared_ai_key`), sealed with Nextcloud's encryption together with the address; never sent to a browser | App config on the Nextcloud server | O | Sign in at the service | Optional; an administrator | Until **Remove key**, a new address without a key, or `occ`; kept when the app is removed | No |
| Added | A table of running answers (`oc_fdn_ai_leases`): a slot, a SHA-256 hash of the user id, a random value, the expiry; no content | The Nextcloud database | O | One running answer per person, and the administrator's limit for all | No switch | 30 seconds, renewed while an answer runs; deleted at its end, on expiry, when the account is deleted and when the app is removed | Yes: it records that a person has an answer running |
| Added | Questions and chat history, time zone and local time. What the agent reads: file and folder names and details, and file text. Calendar entries, tasks, contacts, mails and Talk messages where the administrator allows them. No Nextcloud user id, name or e-mail | The request to the organisation's own AI service | O | Answer the person | Only when an administrator picks an own AI service | As the organisation agrees with the service. Nextcloud keeps no copy | Yes |
| Added | The AI mark of a copied answer. A record signed with a key in the browser holds hashes of the content, the model's name and the device clock's time. No user id, address or service name | The copied answer; the browser's storage for this Nextcloud user and address | O | Show that an answer was made with AI | On; no switch | Until **Your data in this browser** or the site's data is cleared | Yes |
| Added | The agent's log in the browser (with a Fadenstack server it exists since 0.2.0-beta.3): names, ids, counts, times and outcomes; never questions, answers or results | The browser's storage | O | Find faults | On; no switch | 500 entries or 7 days | Yes |
| Added | A background job that retries the erasure of a deleted account's agent history. It is keyed by the owner hash the history tables hold, not by the user id | Nextcloud's background jobs | G, O | Finish the erasure | No switch | Until the erasure succeeds | No |
| Changed | Five warnings: only a fixed text and the kind of error | Nextcloud's log | G, O | Report a fault without the error's text | No switch | As Nextcloud's log | No |
| Added | One warning per failed call to the Fadenstack server: the call and the kind of error. With an own AI service, one warning per unexpected failure, with only the kind of error. Refusals, such as the rate limit, a rejected key, a timeout or an unreachable service, write none | Nextcloud's log | G, O | Report a fault | No switch | As Nextcloud's log | Yes: Nextcloud adds the user to every log line |

### Known limitations

These are the known limits of 0.2.0, in both modes unless a line says otherwise. Two more, found by the fault tests,
are on the [known limitations](docs/known-limitations.md) page.

- If the AI service runs on vLLM, SGLang or llama.cpp, the thinking levels **Low**, **Medium** and **High** all only turn thinking on. They do not change how long the model thinks.
- With an own AI service, a model such as qwen3:4b on Ollama sometimes writes its reasoning into the answer. The panel
  then shows that reasoning as answer text.
- With an own AI service, a person cannot connect an AI of their own, such as their own Ollama.
- With an own AI service, someone who receives a copied answer cannot check the mark's signature, and the panel offers
  no check. The record holds the computer's clock time; nothing carries a time-stamp.
- With an own AI service, **Stop** can take up to about 5 seconds to end an answer while the service sends nothing.
- **Check the connection** shows a context length only for Ollama, vLLM and SGLang.
- A model can still be misled by text it reads. Its answer can then be wrong or carry a misleading link. With a
  Fadenstack server, read each card before you allow a change.
- The data mark does not cover every name. The name of a file you include stands outside it, and the agent's own
  receipt for a change can repeat a name.
- A model can write a call to a tool as text, for example `[Tool call of nc_tasks_create with {...}]`, instead of
  making the call. Nothing is changed then; ask again.
- If a search finds a file shared with **Allow download and sync** off, the chat stops answering. So does a
  chat that includes such a folder. Start a new chat without that file or folder.
- The same happens when a search finds a file in a folder that the administrator's rules protect.
- A PDF that takes longer than 10 seconds to read is not read.
- The agent works in Mail and Talk only with the versions listed under Fixed in 0.2.0-beta.3. On Nextcloud 32 that is
  Mail only, and on Nextcloud 31 neither app. When a later release line of Mail or Talk is installed, the agent has no
  tools for that app until a release of Fadenstack Agent supports it.
- Some editors drop the AI mark of a copied answer when you paste it. The Help's "AI marks" page lists the ones tested.
- With a Fadenstack server, copied answers and saved chats can lack the AI mark without notice. This happens while the server cannot sign, and briefly while Nextcloud does not answer. Say that AI made them.
- Some messages can be in English: those from the Nextcloud server's side of the app (for example "The selected file
  changed. Select and include it again."), and those from the Fadenstack server or, with an own AI service, the
  service's error texts.
- **Experimental: development mode** is off by default and for testing only. With a Fadenstack server, it unlocks the
  untested tools described under 0.2.0-beta.1. With an own AI service, those apps stay off. In both modes, it allows
  HTTP on localhost.
- The limits of the beta versions, as they stood then: [known limitations](docs/known-limitations.md).
- A chat stops answering once content it read in Talk, Mail, Calendar, Tasks or Contacts changes. After it read a
  mailbox, one new mail is enough. Reading again does not help. Start a new chat.
- If someone edits a file during a chat, the agent goes on with the text it read before and is not told. Start a new
  chat for the new text.
- In a Talk room where someone writes about every second, even the first question can break off. The panel then says
  "Something went wrong. Try again."
- If Nextcloud runs on Apache and its web addresses contain `index.php`, every question about mail fails. Set
  `'htaccess.RewriteBase' => '/'` in `config.php` and run `occ maintenance:update:htaccess`. In a subfolder, use its path.

Report a vulnerability to security@fadenstack.com, never in a public issue. Help:
<https://fadenstack.com/support/> (German: <https://fadenstack.com/de/support/>).

## [0.2.0-beta.3] - 2026-12-14

A repair of the 0.2 preview, on the App Store's beta channel: Mail and Talk work
with the current versions of both apps. It works only with a Fadenstack server
(governed mode). Update from 0.2.0-beta.2.

### Security fixes

- **Reading a PDF (affects 0.2.0-beta.1 and 0.2.0-beta.2, low severity).** Reading a
  PDF now stops after 10 seconds at the latest, with a message. **Stop** now ends the
  reading at once. Before, the limit was 30 seconds, the agent could then wait without
  an answer, and **Stop** did not always end the reading.

### New

- The text the agent reads from your Nextcloud apps now reaches the model marked as
  data. A model can still be misled, so read each card before you allow it.
- The settings page says when the installed version of Mail or Talk is not
  supported. The app's card there names the installed version and the supported ones.
- The App Store and Nextcloud's list of apps show the app under **AI**. Before, it
  was under **Customization**.

### Fixed

- Mail and Talk work with the current versions of both apps. 0.2.0-beta.1 and
  0.2.0-beta.2 worked only with Mail 5.13.1 and Talk 25.0.7. With any other version,
  the agent had no tools for that app, and nothing said why. Supported are now:

  | App | Versions | Nextcloud |
  |---|---|---|
  | Mail | 5.13.1 and later 5.13 versions | 32 to 35 |
  | Talk | 23.0.15 and later 23.0 versions | 33 |
  | Talk | 24.0.9 and later 24.0 versions | 34 |
  | Talk | 25.0.7 and later 25.0 versions | 35 |

- `SECURITY.md` said that each release line gets security fixes for five years. The
  table in that file is right: version 0.2 gets them until at least 8 December 2027,
  which we may extend.
- The package's inventory and its SBOM now name the libraries inside `webdav`'s prebuilt
  browser file, with their real versions and licences. Seven published advisories name
  these versions. The app does not run the code they describe, and `.vex/openvex.json`
  gives the reason for each.

### Data fields

Compared with 0.2.0-beta.2. Mode G is governed (with a Fadenstack server), the only
mode of this release.

| Change | Field | Where | Mode | Purpose | Default and who can switch it | Retention | Works agreement? |
|---|---|---|---|---|---|---|---|
| Changed | What goes to the model: a line before and a line after the text of an included file and each result the agent reads. The first line says where the text came from and that it is data. Characters that hide text from people are removed | The request to the organisation's Fadenstack server | G | Tell the model which text is data | On; no switch | As the chat, which stays in the page | Yes: what reaches the server changes (two lines more; they carry no personal data) |

### Known limitations

The limits of 0.2.0-beta.1 and 0.2.0-beta.2 (below) still apply, with one change: what
the agent reads is now marked as data in the text itself, and no longer only in the
agent's instructions. In addition:

- The mark does not cover every name. The name of a file you include stands outside
  it, and the agent's own receipt for a change can repeat a name.
- The agent works in Mail and Talk only with the versions listed under Fixed. On
  Nextcloud 32 that is Mail only, and on Nextcloud 31 neither app. When a later release
  line of Mail or Talk is installed, the agent has no tools for that app until a release
  of Fadenstack Agent supports it.
- A PDF that takes longer than 10 seconds to read is not read.

Report a vulnerability to security@fadenstack.com, never in a public issue. Help:
<https://fadenstack.com/support/> (German: <https://fadenstack.com/de/support/>).

## [0.2.0-beta.2] - 2026-12-10

A security fix for the 0.2 preview, on the App Store's beta channel. It works only
with a Fadenstack server (governed mode). Update from 0.2.0-beta.1.

### Security fixes

**Files shared with download turned off (affects 0.2.0-beta.1, fixed in
0.2.0-beta.2).** In 0.2.0-beta.1, the agent could read files that were shared with
the person with download turned off (the share's "Allow download and sync"
unticked). Nextcloud blocks downloading such a file, but the agent read files
through Nextcloud's server-side file interface and did not check that setting
itself. So a person who had received such a share could ask the agent to read the
file. The agent then passed the file's content to the model the organisation
configured on its Fadenstack server: for a text file its first 50,000 characters,
for a PDF the whole file up to 10 MB. The agent's answers could repeat that
content, and search could return excerpts from it.

This affected user, group and Teams shares and files inside a shared folder, on
Nextcloud 33, 34 and 35, whether viewing without download
(`shareapi_allow_view_without_download`) was allowed or not.

From 0.2.0-beta.2, the agent treats such a file as metadata only: it sees the
file's name and details, not its contents. It checks the file's own share and
every shared folder above the file. Reading the file, search excerpts, writing next
to it and undo previews refuse with a message. Files that are shared with download
allowed, and the person's own files, work as before.

- **Impact:** confidentiality. Content that the share's owner had kept from
  download could reach the model the organisation configured, and the person
  through the agent's answers. Integrity and availability are not affected.
- **Severity:**
  - CVSS 3.1 base score 6.5 (Medium),
    `CVSS:3.1/AV:N/AC:L/PR:L/UI:N/S:U/C:H/I:N/A:N`.
  - CVSS 4.0 base score 7.1 (High),
    `CVSS:4.0/AV:N/AC:L/AT:N/PR:L/UI:N/VC:H/VI:N/VA:N/SC:N/SI:N/SA:N`.

We know of no exploitation.

**What administrators should do:**

1. Update the app to 0.2.0-beta.2.
2. Check whether the agent was used with files that were shared with download
   turned off:
   - In Nextcloud, find the shares with download turned off, and who received
     them.
   - In the Fadenstack console, two pages show when the agent ran `nc_read_file`
     and `nc_search_content`:
     - **Agents**, then the Nextcloud agent, then **Activity**, under "What the
       applications reported";
     - **LLM Calls**, under **Requests**.

     They don't name the file. They don't name other people either.
   - The Fadenstack server doesn't keep the agent's chats; they stay in the
     person's browser page. If your server records request traces with content
     (privacy mode "full" or "redacted"), the traces can hold what the agent read,
     or parts of it.

### New

Nothing new in this release.

### Fixed

- Help, "What it can do" (English and German): files shared with you without
  download permission are named as the exception. The agent sees their name and
  details, not their contents.
- The time zone row of the 0.2.0-beta.1 Data fields said the organisation's server
  keeps it with the chat. The Fadenstack server keeps no agent chats; the row now
  says where it can be kept.

### Data fields

Compared with 0.2.0-beta.1. Mode G is governed (with a Fadenstack server), the only
mode of this release.

| Change | Field | Where | Mode | Purpose | Default and who can switch it | Retention | Works agreement? |
|---|---|---|---|---|---|---|---|
| Changed | The contents of a file shared with the person with download turned off: its text, a PDF's bytes, search excerpts | Was: read and sent from the browser to the organisation's Fadenstack server and its model when the agent read the file. Now: not read; the agent gets only the file's name and details | G | Respect the share's download setting | On; no switch | Not read, so not kept anywhere | Yes: what reaches the server changes (it gets less) |

### Known limitations

The limits of 0.2.0-beta.1 (below) still apply. In addition:

- A file shared with you with download turned off ("Allow download and sync"
  unticked) is metadata only for the agent: it sees the file's name and details,
  not its contents.

Report a vulnerability to security@fadenstack.com, never in a public issue. Help:
<https://fadenstack.com/support/> (German: <https://fadenstack.com/de/support/>).

## [0.2.0-beta.1] - 2026-12-08

The 0.2 preview, released as `0.2.0-beta.1` on the App Store's beta channel. It works
only with a Fadenstack server (governed mode). See
[known limitations](docs/known-limitations.md).

### Security fixes

This is the app's first published release. It bundles DOMPurify 3.5.1 (the
source's 0.1.16 had 3.4.17), with the fixes for GHSA-hrxw-jjj6-2g2j and
GHSA-qm7q-q8h9-jg8q. Both concern DOMPurify's `SAFE_FOR_TEMPLATES` option, which
nothing in the app sets.

### New

- Sign-in without a password: pair the browser with the configured Fadenstack
  server. Pairing and password sign-in share one in-memory token store.
- When an organisation turns the agent off (Fadenstack 0.7.1), the app stops its
  reads and writes in Nextcloud and says "Your organisation turned this agent off."
  in the person's language. It does not try again. The chat shows the same words
  with "Check again", and asks the model nothing until the agent is on again.
- "Stop everything" in the panel's header: one press, with no confirmation, stops
  the running answer, cancels the changes waiting for approval in Nextcloud, and
  ends the agent's grants on the Fadenstack server. What the person allowed
  "always" stays. Its result line clears itself after 8 seconds.
- An answer copied out of the chat carries the AI mark in its HTML: a record the
  organisation's Fadenstack server signs from the text's hash. The plain text is
  copied as it is; code is not marked. When the organisation's policy requires the
  mark and it cannot be made, nothing is copied and the chat says so.
- When a Nextcloud account is deleted, its action journal (the snapshots for Undo)
  and its open approvals go with it, instead of expiring after 7 and 30 days.
  Disabling or removing the app erases the whole journal, the open approvals and
  every person's stored workflow-engine keys; the organisation's settings stay, so
  the app comes back paired. `occ app:remove --keep-data` keeps everything.
- `SECURITY.md`: how to report a vulnerability. Version 0.2 gets security fixes
  until at least 8 December 2027.
- The release package carries `SECURITY.md` and `CHANGELOG.md`, and its
  third-party inventory names a licence for every component.
- A release workflow: a tag builds the package and a GitHub release, and core's
  shared supply-chain workflow adds the SBOM (CycloneDX, BSI TR-03183-2), the
  vulnerability report (OpenVEX, CSAF), a keyless cosign signature and GitHub's
  attestations. Run by hand it is a dry run. RELEASING.md says how the package
  is signed with the app's key for the App Store, which stays outside GitHub.
- `scripts/version.mjs` sets and checks the version in package.json, its lock,
  `appinfo/info.xml` and what the app reports to the Fadenstack server.
- **Source code (AGPL-3.0)** in the panel's settings opens the app's public repository
  (github.com/fadenstack/faden-agent-nextcloud) in a new tab, without a Referer and with
  nothing added to the address. Get started in the Help says where to find it.
- Mail and Talk carry the AI line and AI marks of Fadenstack's Outlook agent. A Mail
  draft the agent writes for anyone outside the organisation starts with "This message
  was drafted with AI on behalf of {name}." in the person's language; every Talk message
  the agent writes does. Text the agent wrote gets Mail's AI flag and a signed record,
  whose id a mail carries in its HTML and a Talk message as its reference;
  translations, corrections, formatting and extracts get none. Sending a draft puts a
  missing line in when its recipients now include someone outside. The approval card
  shows the final text. See [Mail and Talk](docs/mail-talk.md).
- Mail and Talk scopes can be `personal`: each person's own Mail accounts or Talk
  conversations, resolved by Nextcloud for the signed-in person.
- Sending in Mail and Talk needs two switches, both off by default: the
  administrator's **Allow sending** for the app (next to "propose changes", which
  it needs) and the person's own **Send for me (preview)** in the panel's
  settings. Each message still waits for the person's Allow on its card, which
  now says that a sent message cannot be called back. Without both the agent can
  still save Mail drafts, and a send is declined with words that say the draft is
  in Mail; Talk is read-only for the agent. Nextcloud checks both switches again
  when the message is allowed and before each step that sends, so turning the
  setting off stops a send that waits. The setting applies from the next message.

### Changed

- **Experimental: development mode** no longer lets the agent write content without an AI
  mark. In Tables, Deck, Collectives, Forms, Notes, Bookmarks, Whiteboard and Flow the
  agent only reads, whatever the administrator sets. In Windmill and n8n it writes only new,
  inactive workflow drafts (also as a copy of an existing workflow), which carry an AI
  mark, and starts no workflow: the run tools (`nc_windmill_run`, `nc_n8n_execute`) are
  refused before any request. The AI marks on files can no longer be switched off;
  `file_provenance_enabled` is not read. Before, in this mode the agent could write in
  those apps and run workflows, and an administrator could switch the marks on files off.
- Mail and Talk work on the product default (no scope policy of the organisation's own). The agent can put what it read
  in the chat, Normal data from any app, file content included, into a draft or a message in the person's own Mail
  accounts and the Talk conversations they are in. The card still shows the full text and every recipient, and Send for
  me and the AI lines still apply. Protected data and public or listed conversations stay closed. Before, a default
  install refused every Mail draft and Talk post; a configured scope policy keeps its own rules.
- After reading other apps on the product default, the agent can still create and update text files in the person's own
  files.
- A change that cannot be offered (where its content may not go, a wrong argument, a target that changed) is declined
  with its reason. The model gets the reason and can say it or correct the call, the person reads it in the tool row,
  and the chat goes on. Before, the turn ended with "Something went wrong".
- The model is told the person's time zone and local time once per turn, at the start of their message, so "tomorrow at 10" means their time.
- The agent's button in Nextcloud's top bar draws its icon as Nextcloud's own header icons do: in the
  bar's text colour at 85 % (full on hover or while open) with the theme's fade from top to bottom, at 20 px.
  On Nextcloud 35 it showed in the dark text colour before.
- The admin settings page uses Nextcloud's own settings sections, switches and fields. Each app under Other
  Nextcloud apps has its own card, which shows what the agent may do there (Off, Read only, Read and propose,
  Read, propose and send). An app's collections and kind of data show once reading is on, and the organisation's
  mail domains sit in the Mail card. The settings and what they save are unchanged.
- Dates in the panel (the record of tool calls, "Your data in this browser", the file cards) follow the
  Nextcloud user's Locale setting, the regional format. The panel's texts and the AI marks still follow the
  language.
- A turn that fails inside the SDK reads as the SDK's sentence ("Something went wrong. Try again."), not the
  app's own: SDK 0.3.1 shows no error's own message (OWASP ASVS 5.0 V16.5.1). The turn still stops before
  anything is written or goes to the model. A refusal before a message goes (the Nextcloud session, the
  off-switch) keeps its words. When Nextcloud ends access to a source during a turn, the turn reads the same
  sentence.
- "Remove my data" also removes the panel's settings of each Nextcloud account that signed in with the same
  Fadenstack account in this browser, and, for another account the person ticks in the confirmation (SDK 0.3.1),
  those of the Nextcloud accounts that signed in with it.
- The Fadenstack TypeScript SDK 0.3.2 from npm (registry signatures and
  provenance verified on install). The chat's copy, link
  and file-saving services come from `@fadenstack/ui-web`. With 0.3.2 the SDK
  refuses a copy whose mark cannot be made when the organisation's policy
  requires the mark (`@fadenstack/provenance`).
- Every app tool call the model makes is checked by the Fadenstack server before
  it runs (see Data fields). The app refuses a server that does not offer the check. Each native
  write still asks for its own approval.
- The administrator's development checkbox is now "Experimental: development
  mode", off by default, with a warning in five languages: the tools it turns on are
  untested; in the apps not listed under Other Nextcloud apps the agent only reads, and
  in a workflow engine it writes only new, inactive drafts, which carry an AI mark, and
  starts no workflow.
- The store listing is in English, German, Spanish, French and Simplified
  Chinese, with three screenshots and links to the user help and the source.
  It says that the text of the files you include, and what the agent's tools
  read, go to the organisation's Fadenstack server and on to its model.
- The administrator guide says that the action journal is written for every
  approved change, whether history is on or off, and for how long.
- German texts address the reader as "Sie" throughout.
- The approval card and the tool modes say in Spanish, French and Chinese too that
  a file action needs your individual approval (also in Auto), as in English and
  German; before, those three said a file change "cannot be undone", which
  Nextcloud's file versions contradict.
- Links in an answer open only for http and https; any other address shows as
  text (SDK 0.3.1). The app's name is quoted in About (SDK 0.3.1).
- The header's menus stay inside the narrow panel by the SDK's own placement
  (0.3.1); the app's anchoring CSS for them is gone. Stop everything's result
  line keeps the app's placement under the button: beside it, where the SDK puts
  it, Nextcloud's fuller header would grow and push the settings out of a 420 px
  panel.
- The app's own screens are in German, Spanish, French and Simplified Chinese:
  all 416 of its strings (German had 89 of them, the others 16), in the SDK
  panel's words wherever the meaning is the same, so panel and app read alike.
  A test keeps every catalogue complete, with the same placeholders. 21 German
  strings and one in each other language that the app no longer shows were
  removed, among them "Allow once" (the card says "Allow").
- "Your data in this browser" in the panel's settings (the SDK's control):
  "Export my data" saves what the agent keeps for this person in this browser,
  "Remove my data…" deletes it after asking: the agent's log and the panel's
  settings. "Remove all my Fadenstack data in this browser…" also deletes the
  log kept before the agent knew who was signed in; "Export the record of tool
  calls…" saves the page's record of tool calls as a web page.
- A small log of the agent's own work in the browser (the SDK's `useBrowserLog`):
  at most 500 entries, those older than 7 days deleted at the next write, never
  a message, an answer, a file's text or a tool's arguments (see Data fields).
  The first entries after the page opens, before the agent knows who is signed
  in, go to a log without a person. "Report a problem" under About copies
  its last entries with "Copy details", tool names replaced and routes as
  templates; in governed mode without an address from the organisation it
  writes no mail and points to the organisation's Help (SDK 0.3.1).
- About (in the panel's settings) has "Help and contact", which opens Fadenstack's
  support page in a new tab (SDK 0.3.0).
- The panel's links to fadenstack.com (the line under the composer, About) say
  they came from the Fadenstack Agent for Nextcloud (`ref=nextcloud-panel`, `ref=nextcloud-about`)
  instead of the SDK's default `sdk`.
- Routine "not marked" notices follow the shared preference; real marking
  failures stay visible.
- The browser CORS helper covers pairing, sign-in revocation and the SDK's
  headers.
- The App Store and Nextcloud's list of apps name "Emagin8 UG (haftungsbeschränkt)
  (Fadenstack)" as the app's author, with a link to the Impressum.
- Help, Product information: the agent finds and reads your files and files shared
  with you; the high-risk uses it is not made for cite the AI Act's Art. 6(1) with
  Annex I, or Art. 6(2) with Annex III; and a new section for employers in Germany
  (the works council, § 26 BDSG).
- `docs/licenses.md` is current, with the audit of the 46 production npm packages
  for which the lock file names no licence (29 Nov 2026).
- Our product's name no longer carries Nextcloud's mark, as Nextcloud's trademark
  guidelines ask: the recommended agent definition is named "Fadenstack Agent", the
  Help, the panel's About and the lists in "Your data in this browser" name the app
  "Fadenstack Agent for Nextcloud", and the events, tasks and
  contacts the agent creates carry `PRODID:-//Fadenstack//Fadenstack Agent//EN`
  (was `-//Fadenstack//Nextcloud Agent//EN`).

### Fixed

- The off-switch's sentence is in the person's language wherever it shows. When
  Nextcloud notices the switch before the chat does, the chat shows its notice
  with "Check again" once, instead of an error line.
- While the agent is off, the Actions dialog says so instead of listing only the
  entries that still load.
- The first change of a session waits up to a minute for the app's view to load
  (it was 15 seconds, which a busy server exceeded). If the view does not load,
  the chat says so in words and nothing is changed; Stop ends the wait.
- A screen reader now reads the AI notice ("Answers are generated by AI and can be
  wrong.") when the message box gets focus, in the panel's language: the box names
  the notice as its description (AI Act Art. 50(5)), from the SDK's panel. Before,
  it was only reachable by reading on past the box.
- After the agent copies, moves or shares a file, creates a folder, or History
  undoes or redoes a change, the included folder stays included. Before, the next
  change in that folder was refused with "The selected file changed" until the
  person included the folder again (Nextcloud gives a folder a new version when a
  file in it changes). Nothing was changed by the refused write.
- The "Stop everything" result line shows under the button for its 8 seconds.
  Before, it wrapped letter by letter in the narrow panel's header and pushed the
  header's buttons down.
- "Write a summary next to this file" works when the agent names the included
  file's folder: the new file goes into that folder, as when it names none.
  Before, naming the folder was refused ("Use a resource returned by search or
  explicitly attached by the user first."). The folder is a place to create in
  only: the agent cannot list or read it through this, and creating never
  overwrites a file that exists. The approval card shows the full path.
- `appinfo/info.xml` validates against the App Store's schema.
- A sign-in revocation is no longer cut off when the person stops the agent.
- Shell scripts and the development containers' files are checked out with LF
  line endings on Windows.
- The integration search test uses its own two-page PDF instead of an
  administrator's default file.
- The third-party inventory says that `fsevents` (an optional macOS file watcher
  of the build tools) is not installed, instead of "review package license". A
  package that names no licence now stops the packaging.

### Data fields

Compared with 0.1.16. Mode G is governed (with a Fadenstack server), the only mode
of this release.

| Change | Field | Where | Mode | Purpose | Default and who can switch it | Retention | Works agreement? |
|---|---|---|---|---|---|---|---|
| Added | The person's time zone and local time (zone name, UTC offset, date and time) | Sent from the browser to the organisation's Fadenstack server and its model with each turn of the chat, at the start of the person's message | G | The model reads and gives times in the person's zone | On; the zone is the person's Nextcloud setting (Language and locale), else the browser's | Not kept by the app, and not in a chat on the server (an agent's chat stays in the page). The server's request traces can hold it only if the organisation records traces with content (privacy mode "full" or "redacted") | No |
| Added | Host tool check: `name`, `arguments` (the tool's full arguments; for a write, the text to be written), `tool_mode`, `origin`, `call_id`, `phase`, `schema_sha256`; headers `x-faden-conversation-id`, `x-faden-turn-id` | Sent from the browser to the organisation's Fadenstack server, `POST /v1/agents/{agent}/tools/check`, before each app tool call the model makes. In 0.1.16 only the person's own history commands were checked | G | The server's policy allows, asks for or refuses each call before the app runs it | On; no one can switch it off | Per the server's policy decision records | Yes |
| Added | Pairing: `agent`, `device_label` ("Nextcloud Files"), `client` (`name` "Fadenstack Nextcloud", `version`, `os` "Browser") | Sent to the organisation's Fadenstack server, `POST /api/agent-tokens/pairings` | G | Sign in without typing the Fadenstack password into Nextcloud | Used when the person chooses pairing; the person | Per the server's sign-in records | Yes |
| Changed | Header `X-Fadenstack-Agent-Token` (the short-lived Fadenstack access token) | Sent from the browser to the organisation's own Nextcloud server with each approved write; Nextcloud checks it with the Fadenstack server (`GET .../profile`) and never stores it | G | The Fadenstack server signs the AI mark under the person's own sign-in | Was: only with history or provider reads on. Now always, since the marks on files cannot be switched off | Not stored | No |
| Added | Copy record: `content_sha256`, `text_sha256`, `media_type`, `edit_kind` ("generated"), `receipt_id`, `model`; then the placement report (tool `copy`, sink `clipboard`, which marks held; never the copied text). The copied HTML carries the record's id | Sent to the organisation's Fadenstack server, `POST /v1/agents/{agent}/provenance/records` and `.../provenance/placements`, each time the person copies an answer out of the chat | G | The AI mark on what leaves the chat (AI Act Art. 50(2)) | On; the organisation's marking policy decides whether a copy that cannot be marked is refused; the person cannot switch it off | Per the server's provenance records | Yes |
| Added | Manifest `device` block: `os` (the browser's platform name, such as "Windows"), `app_version`, `plugins` and `mcp_programs` (both empty in this app) | Sent to the organisation's Fadenstack server, `PUT /v1/agents/{agent}/manifest`, when the agent starts | G | The console's list of devices per person | On; no one | Per the server's manifest records | Yes |
| Added | `arguments_sha256` (the SHA-256 of a tool call's arguments, not the arguments) in the `tool.executed` and `approval.decided` events | Sent to the organisation's Fadenstack server, `POST /v1/agents/{agent}/events`, when the server's profile asks for it (Fadenstack 0.7.1 does) | G | Ties the server's record of each call to the arguments that were checked | On with Fadenstack 0.7.1; no one | Per the server's event records | Yes |
| Added | Record of tool calls: one entry per call, with `time`, `app`, `agent`, `chat`, `turn`, `tool`, `class`, `source`, `server`, `decision`, `scope`, `outcome` and `argumentsSha256` (no content) | Kept in the page's memory only (the SDK's `MemoryAuditLog`); no browser database | G | Shows the person what the agent did and who allowed it | On; no switch | Gone when the page closes | Yes |
| Changed | Action journal (`fdn_journal` and its `fdn_jr_*` tables: which change the agent made for whom, when, its state and an encrypted snapshot) and open approvals (`fdn_provider_tickets`) | Nextcloud's database | G | Undo and Redo of approved changes | On; no one | Was: 7 days for snapshots, 30 days for the rest, also after the account was deleted. Now also erased when the account is deleted, and when the app is disabled or removed | Yes (it records what a person had the agent do) |
| Changed | A person's workflow-engine keys (user preferences `engine_connection_*`) | Nextcloud's database, sealed with the instance secret | G | Read n8n and Windmill workflows and save new drafts under the person's own key | Set by the person | Was: until the person disconnects or the account is deleted. Now also erased when the app is disabled or removed | No |
| Added | The agent's log in the browser: per entry the time, level, category, event, message and fields such as a tool's name, a request's route (as a template), status and duration, and turn and conversation ids; never a prompt, an answer, a file's text or a tool's arguments or result | The person's browser, IndexedDB `fadenstack-log:<tenant>:<user>`; the entries before the agent knows who is signed in: `fadenstack-log`, without a person | G | Troubleshooting: "Report a problem" copies its last 50 entries (tool names replaced) for the organisation's IT, on the person's click; nothing is sent | On; no switch. "Remove my data…" in "Your data in this browser" deletes the person's log; "Remove all my Fadenstack data in this browser…" also the one without a person | At most 500 entries; older than 7 days deleted at the next write; the oldest dropped first | Yes (it records which tools the agent ran for the person, and when) |
| Changed | Link parameter `ref` (`nextcloud-panel`, `nextcloud-about`; before, `sdk-panel` and `sdk-about`) and `v` (the SDK's major.minor) | In the address of a fadenstack.com page the person opens from the panel; reaches fadenstack.com only when they open it | G | Lets the website and its support page tell which agent a visit came from | On; no one | Per fadenstack.com's privacy policy | No |
| Added | `localStorage` key `fadenstack_agent.<Nextcloud user>.principal`: the tenant and user id of the Fadenstack account this Nextcloud user signed in with (the server's ids, as the SDK's database names in this browser already carry them) | This browser, on the Nextcloud server's site | G | Let "Remove my data" for that Fadenstack account find this Nextcloud user's panel settings | Written at each sign-in; no switch | With the user's panel settings: "Remove my data" by this user, or for the Fadenstack account they signed in with | No |
| Changed | App manifest `version` | Sent to the organisation's Fadenstack server, `PUT /v1/agents/{agent}/manifest` | G | Now the app's own version; before, a fixed "0.1.5" | On; no one | Per the server's manifest records | No |
| Added | The SDK's app record: `app` ("Nextcloud Files"), `agents`, `firstSeen`, `lastSeen`, and `server` (the address the agent's sign-in is kept under) | The person's browser, IndexedDB `fadenstack-apps:<tenant>:<user>` | G | Let "Remove my data" tell this app's data from another app's, and name another Fadenstack account by its server | Written at each start; no switch | Until the app's or the person's data is removed | Yes (it records when the person first and last started the agent in this browser) |
| Changed | "Remove my data" also offers this browser's other Fadenstack accounts (their databases `<base>:<tenant>:<user>`, their `localStorage` keys, and the panel settings of the Nextcloud users who signed in with them), each only when the person ticks it | The person's stores in this browser | G | Let the person remove all their data in this browser, not only the account in use | None ticked; the person ticks | Another account's removal can now end it too | No |
| Added | `arguments_sha256` in the answer to a call the Fadenstack server holds for approval | Sent to the organisation's Fadenstack server, `POST /v1/agents/{agent}/approvals/{approvalId}` | G | Identify the held call's arguments by hash, without the arguments | When the server's profile asks for it (Fadenstack 0.7.1 does); no one | Per the server's event records | Yes |
| Added | "Copy details" in "Report a problem": the app and its version, the SDK's version, the system, the mode, the agent (name, version, model), the Fadenstack server's address, the time, an error's code and request id, and the agent's last 50 log entries; no chat content, no person or user id | Copied to the clipboard when the person presses "Copy details". This app writes no mail: it has no support address from the organisation | G | Let the person give the organisation's IT what it needs to look at a failure | Only on the person's click | Not kept by the app | No: the person passes it on or not |
| Added | Log events 2018 (an entry left out of the manifest's `device` block), 2031 and 2098 (a round asked again: turn id, round), 2032 (the round limit: turn id, rounds), 2033 (a call that failed again with the same arguments: turn id, tool name, count), 2095 and 2096 (the history budget: turn id, round, token counts), 2097 (a chat stage took `read_result` out) and 2099 (a round without an answer: turn id, round, finish reason, token counts) | The agent's log in the browser (above) | G | Say what the history budget did, and why an answer was missing | On; no switch | As the agent's log | Yes, as the log they join |
| Changed | What goes to the model: when the model's window is known (Fadenstack 0.7.2 names it), the history has a budget. A tool result longer than a quarter of it goes cut, with a footer; after a turn, a result longer than 8,000 characters goes as an 800-character preview with its id (the three newest stay whole); past the budget the oldest turns go, and a note at the end of the person's newest message says so | The request to the organisation's Fadenstack server | G | Keep each request inside the model's window | On when the window is known; no switch | The chat in the page keeps everything; requests carry less | Yes: what reaches the server changes (it holds less; the note carries no personal data) |
| Added | `read_result` calls (the SDK's tool that reads an earlier result of the chat back): the tool's name and the hash of its arguments, never the text it searches for | The record of tool calls in the page's memory, and the tool events sent to the organisation's Fadenstack server | G | Let the model read an earlier result back instead of answering from memory | On when the model's window is known; no switch | As the record of tool calls, and per the server's event records | Yes: the record of tool calls it joins |
| Changed | What goes to the model: one more request in three cases, each with a note from the app: when a round after tool results stops with nothing written ("write your answer to the person now, from the results above"); when a reply is a tool's arguments written as text ("your last reply was the arguments for `<tool>` written as text, not a call"); and when a turn reaches its 16 rounds, without tools, for a short account of what was done, what failed and what is left | The request to the organisation's Fadenstack server | G | An answer instead of an empty turn, of arguments shown as the answer, or of silence at the round limit | On; no switch | The notes are not kept; the account at the round limit is the turn's answer | Yes: one more request reaches the server; the notes carry no personal data |
| Changed | A failed call's result gets a fixed line when the same tool failed with the same arguments in two or more rounds of a turn ("this call has now failed 2 times with the same arguments …") | The chat in the page; the request to the organisation's Fadenstack server | G | Stop the model from repeating a failing call | On; no switch | As the chat | Yes: a fixed line more reaches the server; no personal data |
| Added | The AI line, with the person's Nextcloud display name, as the first line of a Mail draft the agent writes for anyone outside the organisation, and of every Talk message the agent writes | The draft and the sent mail; the Talk message; the recipients and the room's members see it | G | Tell people that AI drafted the message (AI Act Art. 50) | On; the person can delete it from a draft in Mail before sending | As the mail or the message | No |
| Added | Mail and Talk record: `content_sha256` (of the agent's text), `media_type` ("text/plain"), `edit_kind`; the record's id in the mail's HTML (`data-ai-generated`, `title`) and as the Talk message's `referenceId` (`faden-` and the id) | Sent to the organisation's Fadenstack server, `POST /v1/agents/{agent}/provenance/records`, when the agent prepares a Mail draft or Talk message it wrote; the id travels with the mail to its recipients and with the message to every member's Talk client | G | The AI mark on what the agent writes (AI Act Art. 50(2)) | On for the edit kinds generated, rewritten and summarised; no switch | Per the server's provenance records; the id as long as the mail or message | Yes |
| Changed | Mail's AI flag (`isAiGenerated`, the `X-AI-Generated: 1` header) | The agent's Mail drafts and the mail they become | G | Mail's own AI mark | Was: on every draft the agent saved; on a sent draft, as the draft had it. Now: on drafts of text the agent wrote (not on translations, corrections, formatting or extracts), and on a sent draft that carries Mail's flag, our mark or the AI line | As the mail | No |
| Changed | Header `X-Fadenstack-Agent-Token` | Now also sent from the browser to the organisation's own Nextcloud server with each Mail or Talk preview; not stored | G | The Fadenstack server signs the record under the person's own sign-in | On; no one | Not stored | No |
| Added | App setting `organisation_domains` (a JSON array of domains) | Nextcloud's app configuration; read when a Mail draft is prepared or sent | G | Decide who is inside the organisation, so mail to them has no AI line | Empty: only the sender's own domain is inside; the administrator | Until changed | No |
| Added | App setting `provider_policy`: `sendEnabled` in the Mail and Talk sections ("Allow sending") | Nextcloud's app configuration; read for each Mail or Talk send and to show "Send for me" in the panel | G | Let the agent send a mail or post a Talk message for the people who turn on "Send for me" | Off; the administrator, only with "propose changes" on | Until changed | No |
| Added | "Send for me (preview)": user preference `send_for_me` with the person (the preference's user), `on`, `at` (when they turned it on, UTC) and `text` (the version of the setting's text they saw, `send-for-me-1`) | The Nextcloud server's user preferences; written when the person turns it on | G | Let the agent send a mail or post a Talk message in the person's name, each one still after their Allow | Off; the person, when the administrator allows sending | While it is on; turning it off deletes it; deleting the account erases it, as does disabling or removing the app | Yes |

**Kept on the device:** in the browser's IndexedDB, the agent's log (new with SDK
0.3.1) and the SDK's app record (new with SDK 0.3.0, its `server` with 0.3.1). The
record of tool calls stays in the page's memory; its row is "Yes" because it records
what a person had the agent do. Chats and approvals stay in memory as before.

**From the SDK:** the table repeats each row of the SDK's own "Data fields" (0.3.0
and 0.3.1) that reaches this app. The SDK's other rows do not: this app uses no
hooks, skills, web search, MCP servers, machine policy, own AI or chats kept in the
browser.

### Known limitations

- The app works only with a Fadenstack server (governed mode).
- No adversarial test across the tools yet: the full fault-injection suite
  (concurrency, races, network boundaries) has not run against the app's tools.
- Text the agent reads (files, mails, Talk messages, calendar and contact entries)
  reaches the model as plain tool results: marked as data in the agent's instructions,
  not fenced. A misled model can propose a wrong change or write a misleading link.
  Every change and every message still waits for your **Allow** on a card that shows
  it, as long as your organisation's definition of the agent keeps that rule (the
  published one does).
- No named pilot yet: the app has not run at a customer under a named pilot.
- A model can write a call to a tool as text, for example
  `[Tool call of nc_tasks_create with {...}]`, instead of making the call. Nothing
  is changed then; ask again.
- Some editors drop the AI mark of a copied answer when you paste it. The Help's
  "AI marks" page lists the ones tested.
- Messages from the Nextcloud server's side of the app (for example "The selected
  file changed. Select and include it again.") and from the Fadenstack server can be
  in English.
- **Experimental: development mode** is off by default and for testing only. It
  unlocks the tools for the Nextcloud apps not listed under Other Nextcloud apps,
  and for workflow engines, each with its own setting; they are untested. In those
  apps the agent only reads; in a workflow service it writes only new, inactive
  workflow drafts (also as a copy of an existing workflow), which carry an AI mark,
  and starts no workflow. It also allows HTTP on localhost.
- Earlier versions' limits, where they still apply: [known limitations](docs/known-limitations.md).

Report a vulnerability to security@fadenstack.com, never in a public issue. Help:
<https://fadenstack.com/support/> (German: <https://fadenstack.com/de/support/>).

## [0.1.16] - 2026-11-11

### Added

- Signed file origin metadata and Markdown front matter, prepared before the
  individual approval and recorded as the exact saved bytes in encrypted History.
- Publisher-pinned signature verification, hash-only signing, native readback and
  a file-mark status under successful writes. Copies retain origin metadata.
- Coherent published SDK 0.3.0-rc.2 provenance helpers; no SDK source changes.

### Fixed

- Compare copied files' cached and storage revisions against their own read-time
  values. Preserve guarded writes, content verification and native cache refresh.
- Refuse late marked-content substitution and changes to the marking policy
  while a proposal waits. Surface native lock errors as HTTP 423.

## [0.1.14] - 2026-11-07

### Added

- Experimental, default-off native Collectives, Forms, Notes and Bookmarks
  adapters using the current Nextcloud session and configured collection scope.
- Exact individual approvals, durable per-step Forms construction, retained
  partial drafts and truthful uncertain-submission receipts. These actions
  have an audit trail without certified Undo.
- Native content previews, protected editor handoff, child-only refresh and
  the shared working overlay and Stop control.

### Fixed

- Reserve chat space once around nested native Notes panels, preserving a
  usable rich editor beside the drawer.
- Require actual native CSRF validation on typed provider routes and refuse
  OCS exemption headers on those extension endpoints.

## [0.1.1] - 2026-10-26

### Changed

- Use one visible SDK toolbar, native body typography and canonical Fadenstack
  avatars, with menus contained within the sidebar.
- Show connection and file metadata in a native Assistant details dialog. Label
  context inclusion and freeze the displayed source for the running response.
- Prevent duplicate sign-in submissions and clear the submitted password.
- Patch Vite to 7.3.7 and follow-redirects to 1.16.2.

### Added

- UI regression coverage for details, sign-in, attachment inclusion and frozen
  context. Native permissions, write approvals and Stop keep their existing behavior.

## [0.1.0]

### Changed

- The chat is the Fadenstack SDK's Vue panel (`@fadenstack/ui-vue` 0.2.0-rc.2) instead of
  a copy of it, with Nextcloud's search cards, write approvals, context bar and account
  as its extensions, in the user's Nextcloud theme.
- The chat speaks English, German, French, Spanish and Simplified Chinese; the user picks
  the language in its settings (Automatic is their Nextcloud language), kept per user in
  the browser.
- Esc closes the panel's menus or stops an answer without also closing the drawer.
- A file operation Nextcloud refuses comes back in its own words ("The file is busy. Try
  again.") instead of "Request failed with status code 409", with a name for what failed
  (`NextcloudLocked`, `NextcloudConflict`, ...) that a write refused after its record was
  signed reports to the server as its failure. A file another app holds locked (Text
  while it is open) is answered 423 Locked instead of 409.
- An approved update brings Nextcloud's file cache up to date: the file's ETag, size and
  time change with the write, so sync clients fetch it and the agent's next read in the
  same chat sees the new text (before, it kept the old ETag and the agent was told the
  file was unchanged).

### Added

- First release
