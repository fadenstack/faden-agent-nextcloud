# Product information

What the Fadenstack Agent for Nextcloud is for and what not, its limits and known risks, what is logged, the settings your Nextcloud
administrator can fix, how long it gets security updates, and where to report a security problem. How to use it is on
the other pages of this Help.

## What it is for

The Fadenstack Agent for Nextcloud is an assistant in Nextcloud Files. It finds your files and files shared with you, by name and, where your Nextcloud has full-text
search, by content. A search by content gives it the matching files, no text from the search index.
It reads text, Markdown, CSV and JSON files and PDFs with text, and answers questions about them. From a file shared with you without download permission, it sees only the name and details,
not the content. It is for adults,
for office work, used by one person at a time. The app is free software under the AGPL.

Your Nextcloud administrator chooses which AI the agent uses:
- **Your organisation's Fadenstack server**, which your administrator connects. With your approval of each change, the
  agent also creates or replaces text files.
- **An own AI service**, an OpenAI-compatible AI service that your organisation runs or rents. Nextcloud passes each
  request on to it. The agent then only reads: it creates, changes, moves and deletes nothing, and it sends no mail or
  chat message. See [Your own AI](own-ai.md).

Fadenstack runs no server and no AI service for you.

If your Nextcloud administrator turns them on, it also works in these apps, each with reading and, where
offered, writing set separately:
- **Calendar:** it reads your events and, after you allow each change, creates, changes or deletes
  one. It invites no one.
- **Tasks:** it reads your task lists and, after you allow each change, creates, changes or deletes a
  task.
- **Contacts:** it finds and reads contacts and, after you allow each change, creates, changes or
  deletes one.
- **Mail:** it reads your mail and, after you allow it, saves a draft; where your administrator allows sending and
  you turn on "Send for me", it can also send a draft in your name.
- **Talk:** it reads a conversation; where your administrator allows sending and you turn on "Send for me", it can
  also post a message there in your name, after you allow it.
- **Notes:** it reads the notes you see in Notes, shared ones included, and the text of a
  note it opens. It only reads.
- **Deck:** it reads the boards Deck lists for you, with their cards. It only reads.
- **Bookmarks:** it reads your bookmarks and those in folders shared with you. It only
  reads.
- **Forms:** it reads your forms, forms shared with you and listed forms open to everyone: their
  questions, never the answers. It only reads.
- **Tables:** it reads the tables Tables lists for you, with their rows, but not a view shared
  with you on its own. It only reads.
- **Collectives:** it reads the pages of the collectives you are a member of. It only reads.

With an own AI service, the agent only reads in these apps too.

**You stay in charge.** The agent works on your instruction and asks before it changes things. AI makes mistakes: it can
misread a document, follow misleading content or write something wrong. Check what it writes and does before you rely on
it, above all before anything is sent, published, deleted or paid. Do not let it make important legal, medical,
financial or safety decisions on its own, and do not use its output as the only basis for a decision about a person.

**Not for high-risk uses.** The agent is not made for the uses that the EU AI Act lists as high-risk (Art. 6(1) with Annex I, or Art. 6(2) with
Annex III), and we specify that it is not to be changed into, or used as, a high-risk AI system. In particular, it is not made
to be used:

- to identify or categorise people by biometric data, or to recognise emotions;
- as a safety component of critical infrastructure, such as traffic, water, gas, heating or electricity;
- in education, to decide on admission, grade learning, place people in a level of education, or watch for cheating
  in tests;
- at work, to select or rank job applicants, decide on promotion, dismissal or other terms of work, assign tasks by
  people's behaviour or traits, or monitor how people work or behave;
- to decide on public benefits or services, assess creditworthiness, price life or health insurance, or sort emergency
  calls;
- for law enforcement, migration, asylum or border control;
- to help courts or authorities find or apply the law, or to influence elections or how people vote.

This is information about the intended purpose, not a licence term. Whoever uses the agent for such a purpose uses it
outside its intended purpose and may become the provider of a high-risk AI system, with the duties that come with it.
The full text is in [Privacy policy and terms](https://fadenstack.com/legal/nextcloud/).

## Limits

- With an own AI service, the agent only reads, and there is no undo history. What the list says below about writing,
  sending and marking files applies with your organisation's Fadenstack server. See
  [The agent only reads](own-ai.md#the-agent-only-reads).
- It works on your files and files shared with you, with your Nextcloud permissions: it cannot open what you
  cannot. From a file shared with you without download permission, it sees only the name and details, not the content. In Files, in the standard setup, it writes only into your own files and shares nothing with anyone. What it can read and how large: see
  [What it can do](what-it-can-do.md).
- In most other Nextcloud apps, the agent works only with
  the app versions that were tested, and it refuses other versions. The release notes list them.
- The apps in which it only reads were tested on Nextcloud 32
  to 35.
- In Files it writes only text files (`.txt` and `.md`). Every change asks first, with the whole text on the card, whatever the
  tool mode (**Tool mode**) says: see [Ask and approve](ask-and-approve.md).
- A new file goes into a folder you included, or into the folder of the file you included, beside the files there and
  never over one; the card shows its full path. Any other folder is refused.
- The app's own screens are in English, German, Spanish, French and Chinese. With a Fadenstack server, the agent shows
  a bar above Files, Calendar or another app when it changes something there. That bar is in English only. Some
  messages from Nextcloud's server side and from the Fadenstack server stay in English.
- A file you select is sent only when you include it and send your message; the chip shows **Next message**, or
  **Not included** when you took the file out.
- With your organisation's Fadenstack server, the app adds only that server's address to the page's connection policy.
  With an own AI service, the app's requests from your browser go only to Nextcloud, and Nextcloud passes each request on
  to the service.
- It stops when you select **Stop**. Your chats and approvals stay in the page's memory and are gone when you close or
  reload it.
- What it writes carries an AI mark: a signed record in Nextcloud and, in a Markdown file, two lines at the top. A file
  that needs no mark (a translation, a correction, a short label) is saved without one; the chat says so only if you
  switched on **Tell me when an answer carries no AI mark**, with the line **No new AI mark was required by the agent's
  marking policy.** Whether a mark survives a paste depends on the program: see [AI marks](ai-marks.md).
- With your organisation's Fadenstack server, an answer you copy with the panel's copy button and a chat you export
  carry an AI mark that the server signs. Plain text and code are copied without one. While the server cannot sign,
  nothing is copied or exported. If marking is switched off on the server, or was never set up, they go without a
  mark, and the panel shows a note. Where you use such text, say that it is AI-generated.
- If marking is switched off on your organisation's Fadenstack server, or was never set up, the agent writes no file:
  the tool call fails.
- If marking is switched off on your organisation's Fadenstack server, or
  was never set up, the agent saves or sends nothing in another app that needs an AI mark there.
- With an own AI service, only an answer you copy with the panel's copy button and a chat you export carry an AI mark. Text you select and copy yourself carries none. Your browser signs its record with a key it makes
  on first use; neither Nextcloud nor a Fadenstack server signs it. See
  [Marks on copied answers](own-ai.md#marks-on-copied-answers).
- With an own AI service, each person has one running answer at a time. All people together have as many as your
  administrator allows: 3 by default, at most 50. Nextcloud passes on at most 60 requests a minute for each person. A request may have
  8 MiB and an answer 32 MiB, and an answer ends after 10 minutes.
- In the other apps it reaches only what your administrator set up for each app, with your Nextcloud permissions.
- **Calendar:** it reads events from 7 days back to 60 days ahead, or a range of up to 400 days on request, at most 50 at a time. Events that are not public are left out (the agent learns only how many) unless your administrator set the agent up for protected data. It creates only one-off events without guests, changes only an event's title, description and place, and changes or deletes no event with guests or repeats. A description it wrote carries an AI mark; a title, a date or a small correction does not.
- **Tasks:** it reads the open tasks of a list (completed ones on request), at most 50 at a time. It creates only one-off tasks with a due day, and changes a task's title, description, due day, priority and whether it is done. A description it wrote carries an AI mark; a title or a date does not.
- **Contacts:** it finds up to 20 contacts for a search of up to 80 characters, or reads up to 50
  contacts of an address book. It writes a contact's name, e-mail address, phone number, note and categories, and takes no photo from a web address. A note it wrote carries an AI mark; names, numbers and addresses do not.
- A calendar or contacts program that syncs with Nextcloud, such as one on a phone, may drop the AI mark of an entry it changes, for example when you edit the entry there.
- **Mail:** it reads the latest 20 mails of a mailbox, or one whole mail, never the content of
  attachments. A mail it writes has at most 64 KiB of text and 50 recipients. It sends only a saved draft, after you allow that one mail, and only if your administrator allows sending and you
  turned on **Send for me (preview)** in the panel's settings; otherwise you send the draft in Mail yourself. A sent mail cannot be undone, and the agent learns only that your mail server accepted it, not whether it arrived. If you edit the draft in Mail yourself, Mail may drop the record id in the mail's HTML part; the header `X-AI-Generated` stays unless you untick **Mark as AI generated** in Mail.
- **Talk:** it reads a conversation's settings, its members (up to 100, with name, user ID and kind of
  account) and its last 50 messages, without marking them as read. A message it posts has at most 4,000 characters, and it posts only where you may write, not in public or listed conversations unless a `scope_policy` allows it, and only if your administrator allows sending and you turned on **Send for me
  (preview)**; otherwise it only reads in Talk.
- **Notes:** it lists the 50 notes changed last, without their text, or reads one note's text in parts
  of 50,000 characters. A note shared with you without download permission gives only its title, category, date
  changed and favourite mark, not its text. Notes in a folder
  with protected data are left out, titles included; a full list says how many. A Files rule that limits the agent
  to some folders does not limit Notes; Notes has its own switch.
- **Deck:** it reads a board's lists and up to 50 cards, with the names of the people assigned as Deck
  shows them (for some, the user name), or one card with its description. It reads no comments and no attachments.
- **Bookmarks:** it reads 50 bookmarks at a time, newest first, or the results of the app's own
  search. An address, also one in a title, goes without a user name and password written in it.
- **Forms:** it reads the questions and options of a form, never its answers.
- **Tables:** it reads a table's columns and up to 100 rows at a time. People and groups in a cell go
  by the name Tables shows (for some people, the user name).
- **Collectives:** it reads up to 100 page titles of a collective, or one page's text in parts of
  50,000 characters. A page shared with you without download permission gives only its title, parent page and date changed, not
  its text. Pages in a folder with
  protected data are left out, titles included; a full list says how many. A Files rule that limits the agent to some
  folders does not limit Collectives; Collectives has its own switch.

## Known risks

- A file from someone else can hide instructions in its text. The agent treats file text as content, but it can still be
  misled. Read each approval card before you allow it.
- With your organisation's Fadenstack server, what the agent reads goes to that server and on to the model. With an own
  AI service, Nextcloud passes it on to that service. See [Your data](your-data.md) and
  [What goes to the service](own-ai.md#what-goes-to-the-service).
- For undo and as evidence, Nextcloud keeps the text of each file before and after every change you approve, encrypted,
  for up to 7 days.
- In the other apps, what the agent reads often holds other people's data, for example the people named in
  an entry or a message. It goes to your organisation's server and the model, or, with an own AI service, to that
  service. The agent cannot undo a change it made there.
- An event the agent creates is shown like your own: people your calendar is shared with see it in full.
- A mail the agent sends goes out in your name and cannot be called back. Check the recipients and the
  text on the card: it can carry what the agent read in the chat, file content included. A mail with any recipient outside your organisation's mail domains, or with none yet, starts with the line "This message was drafted with AI on behalf of `<your name>`."; inside the organisation a mail carries only the header `X-AI-Generated`. Where the agent wrote the text, it also carries the id of a signed record in its HTML part. If you send a saved draft yourself, it is your mail: take the
  line out only once you have read the text and send it as your own.
- A Talk message goes to everyone in the conversation in your name, with a notification, and starts with the line "This message was drafted with AI on behalf of `<your name>`." The agent cannot take it back. Like a mail, it can carry what the agent read in the chat, file content included.
- The experimental setting (**Experimental: development mode**) is for testing only, never for production. It unlocks
  tools for other Nextcloud apps (such as Whiteboard) and for outside workflow
  services (n8n, Windmill). They are untested, and some call outside systems. In those apps the agent only reads; in a
  workflow service it writes only new, inactive workflow drafts (also as a copy of an existing workflow), which carry an AI mark, and starts no workflow. Your own cookie is passed on to Nextcloud's own address, and your key for an outside service goes to that
  service.
- The agent's own record of tool calls is kept only in the page's memory. While the page is open, you can save it as a
  web page under **Your data in this browser**. With your organisation's Fadenstack server, the lasting records are
  that server and Nextcloud (below). With an own AI service, no Fadenstack server keeps records, and the service's
  operator decides what the service keeps.
- With an own AI service, your organisation chooses the service and makes the contract with it. No Fadenstack server
  checks the requests or tool calls. Nextcloud passes what the agent reads on to the service without masking personal
  data. See [Your own AI](own-ai.md).
- With an own AI service, a copy of an answer made with the panel's copy button, or an exported chat, is labelled as made with AI in a form programs can read, without a time-stamp.
  The label names a record that your browser signed and keeps. The record does not name the browser profile, the
  Nextcloud address or the person. Someone who receives the copy cannot check the signature, and the panel offers no
  check in this version. Any script on that
  Nextcloud address in that browser profile can use the key. This includes other Nextcloud apps and browser extensions
  that can access the page. See [What a mark does not prove](own-ai.md#what-a-mark-does-not-prove).
- With an own AI service, whether an answer carries a text watermark depends on the service and on how its operator
  started it. See [Text watermark](own-ai.md#text-watermark).

## What is logged

- **With an own AI service,** the app sends no reports, checks or hashes to a Fadenstack server. The points below on
  the server apply with your organisation's Fadenstack server.
- **On your organisation's server,** the app reports after tool runs and approvals: which tool ran, how long it took and
  how it ended, your approval decisions, and statistics for each chat. Never what was read or written. Neither you nor
  your administrator can switch these reports off while the agent uses that server. At start it also reports a short description of your operating
  system and the app's version. The server keeps the latest report for each device and removes a device it has not heard
  from for 90 days.
- The server also receives what goes to the model (your messages, the included file's details and text, and what the
  tools read) and, before every tool runs, that tool's whole input: the text to write, the search words. This check
  cannot be switched off either.
- A hash of each file the agent writes, of each answer you copy with the panel's copy button and of each chat you
  export goes to the server so that it can sign the AI mark.
  Never the text.
- A hash of each entry or message the agent marks in another app goes to the server so that it can sign
  the record. Never the text.
- **In Nextcloud,** for each change you approve, a journal keeps the file's text before and after, encrypted, for
  7 days, and the record of the change without the text for 30 more days. A change whose result is unclear is kept until
  it is inspected. This happens whether or not History is on. Nextcloud's own log holds no content.
- **In this browser,** your language, a display setting and the agent's log are kept. The log says which requests the
  agent made and when, which tools ran, and errors; never your messages, the answers, file contents or what a tool was
  given. It keeps at most 500 entries; entries older than 7 days are deleted the next time the agent writes to it.
  **Your data in this browser** in the panel's settings exports and removes them. **Report a problem** copies the
  log's last 50 entries, with tool names replaced, only when you select **Copy details**; the app sends nothing.
- **In this browser, with an own AI service,** the agent also keeps the key that signs your marks. With it are the
  signed records and a log of at most 2,000 entries without content. That database is not encrypted. **Your data in
  this browser** removes them, and the next copy makes a new key.
- **In Nextcloud, with an own AI service,** a table holds one entry for each running answer: a hash of your user id, no
  content. The entry is deleted when the answer ends. An entry left behind, for example after a crash, stops counting
  30 seconds after its last renewal. The next answer deletes it. Deleting your account, or disabling or removing the app,
  deletes it too. If a request fails for an unexpected reason, the app writes a warning to Nextcloud's log. It names only
  the kind of error, without content, address or key. Nextcloud adds its usual fields, such as the user.
- **In Nextcloud,** for each change you approve in another app, the journal keeps the content concerned,
  with any recipients, encrypted, for 7 days, and the record without it for 30 more days. It is a record only, kept as evidence and to check a change whose result is unclear: the agent cannot undo these changes.
- **In Nextcloud,** if you turn on **Send for me (preview)**, your user settings keep that it is on, when you
  turned it on and which version of its text you saw. Turning it off, or deleting your account, deletes that.
- **What erases the journal:** deleting your Nextcloud account erases your rows at once. If that fails, a background job
  tries again every hour until they are erased. If Nextcloud cannot schedule that job, they expire as above.
  Disabling or removing the app erases the whole journal, all open approvals and the keys people stored for outside workflow services. If the administrator removes the app with `occ app:remove --keep-data`, they stay. Files the agent
  wrote stay in your Files, with their marks.
- **What stays with an own AI service:** disabling or removing the app keeps the service's address and its encrypted
  API key in Nextcloud's app settings. A re-enabled app therefore works again at once. **Remove key** in the settings,
  or `occ config:app:delete fadenstack_agent shared_ai_key`, deletes the key.
- Content is not written to any log, and there is no switch for it. See [Your data](your-data.md) for the rest, and for
  how to export a chat.

## Settings your administrator can fix

Your Nextcloud administrator sets these in the Nextcloud administration, under "Additional settings", in the form
**Fadenstack Agent**, and with Nextcloud's `occ` command (app values). A change takes effect when people reload Files.

| Setting or app value | What it does | If not set |
|---|---|---|
| **Enable integration** | Switches the agent on for everyone | off |
| **Which AI the agent uses** | **Fadenstack server**, or **Own AI service**: an OpenAI-compatible service that Nextcloud passes each request on to. With an own AI service the agent only reads | Fadenstack server |
| **Fadenstack server origin** | Your organisation's Fadenstack server, with `https://`; while it is chosen, the only address the app talks to | none |
| **Published agent identifier** | The agent the Fadenstack administrator published for Nextcloud | none |
| **AI service address**, **Kind of server**, **Model** | The own AI service, its kind and the model every request uses. The address uses `https://` unless plain http is allowed | none; kind: OpenAI-compatible (other) |
| **API key** | The key for the own AI service, if it needs one. Nextcloud stores it encrypted, does not show it again and gives it to no browser. **Remove key** deletes it | none |
| **Answers at the same time** | How many answers of the own AI service run at once, for all people together: 1 to 50. Each person has one at a time | 3 |
| **Allow local addresses**, **Allow plain http** | The own AI service may use a local or private address, or plain http: see [Addresses](own-ai.md#addresses) | off |
| `history_enabled` | History: tools to undo, redo or inspect an earlier update of a text file, each with its own approval. No effect with an own AI service | off |
| `files_reads_enabled` | Folder overview and shares: lists a folder's tree and with whom a file is shared | off |
| `scope_policy` | What the agent may reach and how much it may do in one turn | only your own Files, private outputs, 30 calls, 10 changes and 256 KiB per turn |
| Mail and Talk while `scope_policy` is not set | A draft or a Talk message may carry what the agent read in the chat, file content included, if all of it is Normal data; protected data and public or listed Talk conversations stay refused. A `scope_policy` replaces this with its own rules | applies |
| **Calendar**, under **Other Nextcloud apps**: may read; may propose changes (only with reading on) | Reading: the agent reads the calendars the administrator set up. Writing: it creates, changes and deletes events there, each after the person's approval, never with guests | off |
| **Tasks**, under **Other Nextcloud apps**: may read; may propose changes (only with reading on) | Reading: the task lists the administrator set up. Writing: creating, changing and deleting tasks, each after the person's approval | off |
| **Contacts**, under **Other Nextcloud apps**: may read; may propose changes (only with reading on) | Reading: the address books the administrator set up. Writing: creating, changing and deleting contacts, each after the person's approval | off |
| **Mail**, under **Other Nextcloud apps**: may read; may propose changes (only with reading on) | Reading: the mail accounts the administrator set up. Writing: saving drafts, each after the person's approval; sending only with **Allow sending**; a visible line for recipients outside the organisation's mail domains, or when there are none yet | off |
| **Talk**, under **Other Nextcloud apps**: may read; may propose changes (only with reading on) | Reading: the conversations the administrator set up. Writing: posting a message in the person's name, only with **Allow sending**, each after their approval, always with the line that it was drafted with AI on the person's behalf | off |
| **Notes**, under **Other Nextcloud apps**: may read | Reading: what the administrator set up, within what the person can open there. Writing cannot be turned on | off |
| **Deck**, under **Other Nextcloud apps**: may read | Reading: what the administrator set up, within what the person can open there. Writing cannot be turned on | off |
| **Bookmarks**, under **Other Nextcloud apps**: may read | Reading: what the administrator set up, within what the person can open there. Writing cannot be turned on | off |
| **Forms**, under **Other Nextcloud apps**: may read | Reading: what the administrator set up, within what the person can open there. Writing cannot be turned on | off |
| **Tables**, under **Other Nextcloud apps**: may read | Reading: what the administrator set up, within what the person can open there. Writing cannot be turned on | off |
| **Collectives**, under **Other Nextcloud apps**: may read | Reading: what the administrator set up, within what the person can open there. Writing cannot be turned on | off |
| **Your organisation's mail domains** | Mail the agent writes to anyone outside these domains, or to no one yet, starts with a line saying it was drafted with AI. The sender's own domain always counts as inside | none |
| **Allow sending** (Mail, Talk) | The agent may send a mail or post a Talk message for people who turn on **Send for me (preview)** in their panel. Each message still waits for their Allow | off |
| **Kind of data**, for each app | **Protected** is for special categories of personal data, such as health data. The agent works with them only with a Fadenstack server. It works with them there only where your administrator's scope policy states that the server is set up for them. With an own AI service, it refuses them. Whether processing them is lawful (Art. 9 GDPR) is for your organisation to check | Normal |
| **Experimental: development mode** | Testing only. Turns on the tools for the Nextcloud apps not listed under **Other Nextcloud apps** and for outside workflow services, each with its own app value: in those apps the agent only reads, and in a workflow service it writes only marked workflow drafts; also allows HTTP on localhost | off |

With an own AI service, the switches for writing, sending and the history have no effect. The experimental apps stay
off, and the agent only reads. With your organisation's Fadenstack server, the administrator cannot switch off the reports to the server or the server's check before each tool runs. The administrator cannot switch off the AI marks either. With an own AI service, there are no
reports or checks, and the browser marks answers copied with the panel's copy button and exported chats, where it can sign them. How long the journal is kept is fixed.
There is no policy file as in the other agents.

### For employers in Germany

The reports on tool runs and approvals that the server receives per person, and the journal of approved changes, show
what a person had the agent do and when. Because they can be used to monitor behaviour or performance, introducing
the agent can need the works council's agreement (§ 87(1) no. 6 BetrVG), and using them needs a legal basis (§ 26
BDSG). The reports cannot be switched off, and how long the journal is kept is fixed.

With an own AI service, no Fadenstack server receives such reports, and the agent makes no changes. What the AI
service keeps about the requests is decided by its operator.

In the other apps the journal also holds, for 7 days, what the agent wrote or sent for the person, with its
recipients.

Whether, and since when, a person turned on **Send for me (preview)** is also kept for that person.

## Security updates and support

The Fadenstack Agent for Nextcloud gets security updates until at least **8 December 2027**. We look into every security flaw reported
to us, fix it without undue delay, and tell you when a flaw is actively exploited. We fix the newest version only; your
Nextcloud administrator updates the app. Keep Nextcloud up to date too.

- **A security problem:** report it privately, as [Support and contact](https://fadenstack.com/support/#security) and
  our [security.txt](https://fadenstack.com/.well-known/security.txt) say. Never in a public issue.
- **Help and other questions:** [Support and contact](https://fadenstack.com/support/). The source code and the issue
  tracker are at [faden-agent-nextcloud](https://github.com/fadenstack/faden-agent-nextcloud).
- **Privacy policy and terms:** [fadenstack.com/legal/nextcloud](https://fadenstack.com/legal/nextcloud/).
