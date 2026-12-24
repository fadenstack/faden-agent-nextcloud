# What it can do

The agent works in your Nextcloud Files. It finds and reads files, answers questions about them, and creates or
updates text files after you allow each change. If your administrator turned them on, it also works in Calendar,
Tasks, Contacts, Mail and Talk, and reads Notes, Deck, Bookmarks, Forms, Tables and Collectives. This page lists its
tools and its limits.

With an own AI service, the agent only reads. See the table in [Your own AI](own-ai.md#the-agent-only-reads).

## Its tools

| The agent can | Asks you first |
|---|---|
| Find files and folders by name, type, folder or date | No |
| Show the details of a file it found, or of the one you included | No |
| List what is in the folder you included | No |
| Read the file you included, or a file it found | No |
| Find passages in one document, with the page or line | No |
| Find files by their contents, where Nextcloud has a full-text index | No |
| Create a `.md` or `.txt` file | **Yes, every time** |
| Replace the text of a `.md` or `.txt` file | **Yes, every time** |

Tools that only read run without a card. Each change shows its own card, with the whole text: see
[Ask and approve](ask-and-approve.md).

Your Nextcloud administrator can also turn on, with Nextcloud's `occ` command:

- History (`history_enabled`): undo and redo the agent's updates of a text file, each with its own approval (see
  [Undo a change](ask-and-approve.md#undo)).
- Folder overview and shares (`files_reads_enabled`): list a folder's tree, and with whom a file is shared.

## In other Nextcloud apps {#other-apps}

If your administrator turned them on, the agent also works in Calendar, Tasks, Contacts, Mail and Talk. It works only
in the calendars, address books, mail accounts and conversations your administrator named, and only in your own.

| The agent can | Asks you first |
|---|---|
| List your calendars, and read the events in a date range (by default from a week ago to two months ahead) | No |
| Create an event without attendees, change one, or delete one | **Yes, every time** |
| Read your open tasks (completed ones too, if you ask) | No |
| Create, change or complete a task, or delete one | **Yes, every time** |
| List your address books, and read or find contacts | No |
| Create, change or delete a contact | **Yes, every time** |
| Read mail in your own accounts | No |
| Save a draft | **Yes, every time** |
| Send a draft | **Yes, every time**, and only while **Send for me** is on |
| Read a Talk conversation you take part in, without marking it as read | No |
| Post a message in a Talk conversation | **Yes, every time**, and only while **Send for me** is on |

To ask about a Talk conversation, paste its link into your message. The agent cannot list your conversations or find
one by its name. It also does not know which one you have open.

![The card for a new event: title Supplier call, start and end in UTC, the description the agent wrote, Allow and Deny](images/apps/calendar-card.png)

### Send for me (preview) {#send-for-me}

The agent sends a mail or posts a Talk message in your name only when your administrator allows sending and you turn
on **Send for me (preview)** in the panel's settings. Each message still shows its own card with its recipients, and
waits for **Allow**. This is a preview and can make mistakes: read each message before you allow it. Once sent, a
message cannot be called back. You can turn Send for me off at any time. Without it, the agent saves a mail as a draft
for you to send yourself, and does not post in Talk.

![The Send for me (preview) window: the switch Let the agent send mail and Talk messages for me, and what it means](images/apps/send-for-me.png)

![The card for a Talk message: the AI line first, no AI marks for the person's own words, and the line Send for me (preview). Once sent, the message cannot be called back.](images/apps/talk-card.png)

### AI marks in other apps {#other-apps-marks}

- **Calendar, Tasks, Contacts:** a description or note the agent wrote carries an AI mark with a record id. Titles,
  dates, places and phone numbers carry none, and neither does text you dictated word for word.
- **Mail:** a mail the agent wrote carries Mail's AI flag and a record id. When anyone receiving it is outside your
  organisation, it starts with the line "This message was drafted with AI on behalf of …". A translation or correction
  of your own words gets neither.
- **Talk:** every message the agent posts starts with that line; a message it wrote also carries a record id.

![The card for a Mail draft to someone outside the organisation: the AI line as the body's first line, Mail's AI flag and the signed AI record](images/apps/mail-card.png)

### Limits in other apps {#other-apps-limits}

- **At most 50 entries per answer.** When there are more, the answer says so; ask for a shorter date range.
- **Private and confidential entries** are not shown, unless your administrator set the agent up for protected data. The
  answer counts the ones it leaves out.
- **Calendar and contacts programs** that sync with Nextcloud, such as one on a phone, may drop the AI mark of an entry
  they change, for example when you edit it there.
- **Agent actions** lists the changes the agent made in these apps. They have no Undo: use the app itself to change
  them back.

## Apps it only reads {#read-apps}

If your administrator turned them on, the agent reads in these apps, on Nextcloud 32 to 35. It changes nothing there.
It asks each app with your own Nextcloud session, so it sees no more than you can open.

| App | The agent reads | It does not read |
|---|---|---|
| Notes | The 50 notes changed last, a title search or one category: title, category, date, favourite. A note's text. Notes shared into your Notes folder too | The text of a note shared with download turned off |
| Deck | The boards Deck lists for you and their lists. Up to 50 cards of a board or one list: title, due date, done, labels, the people assigned. A card's text | Board members, comments, attachments, archived cards |
| Bookmarks | 50 at a time, newest first, or the app's search: title, address, tags, date added. Shared folders too | A user name and password in an address or title. The page behind the address |
| Forms | Your forms, forms shared with you and listed forms open to everyone: title, state, end date, questions and options | Answers and their number. Who a form is shared with |
| Tables | The tables the app lists for you: columns, and up to 100 rows at a time | A view shared on its own |
| Collectives | Your collectives: the 100 pages changed last or a title search. A page's text | Pages in the trash. A collective shared by one page only. Text with download turned off |

- **Names of people** in Deck and Tables are the names the app shows. For some, that is their user name.
- **Protected data:** with your administrator's rules for protected content, the agent leaves out such notes and pages,
  titles included. A full list says how many it left out; a search does not.
- **Deck:** a list with more than 50 cards cannot be read to the end.
- **Forms:** of a form over 50,000 characters, it reads only the first questions.
- **Tables:** a cell over 50,000 characters is cut.

![Tables with the table Pantry stock and the Fadenstack Agent panel beside it. Asked about star anise, the agent reads the table and answers 31](images/apps/reads-tables.png)

![Collectives with the page Lantern rules and the Fadenstack Agent panel beside it. Asked about spare wicks, the agent quotes the page and names its source](images/apps/reads-collectives.png)

## What it works on

- Your own Files: what you can open in Nextcloud, including files others shared with you. A file shared with you
  without download permission ("Allow download and sync" turned off) is the exception: the agent sees its name and
  details, not its contents. Your Nextcloud permissions apply to every step; the agent cannot open what you cannot.
- In Files it writes only into your own files and shares nothing with anyone. In Mail and Talk it can put what it read
  in this chat, file content included, into a draft or a message. The card shows the full text and every recipient, and
  it saves or sends nothing before you select **Allow**. It does not post in public or listed Talk conversations, and it
  does not put content marked as protected into a mail or a Talk message.
- It reads text, Markdown, CSV and JSON files and PDFs with text in them.

## Limits

- **One file or folder per message.** Several files are not combined.
- **Formats it cannot read:** Word, Excel and PowerPoint files, scanned pages without text, and PDFs with a
  password. Some PDFs are read only in part; the answer then says so.
- **Sizes:** text files up to 2 MiB and PDFs up to 10 MiB; it reads up to 50,000 characters and 50 pages of one file.
  What it writes is up to 256 KiB.
- **Time for a PDF:** reading a PDF stops after 10 seconds at the latest, with a message. **Stop** ends it at once.
- **Search in file contents** needs Nextcloud's full-text index. It can miss locked files, and new or changed ones
  until the index is updated.
- **"Latest"** means last changed, not a date written in the document.
- **Per message:** at most 30 tool calls and 10 changes. A file you included stays valid for one hour, and a card
  waits up to ten minutes.
- **Answers can be wrong.** The agent can misread a document, and a file from someone else can contain text written to
  mislead it. What the agent reads from your Nextcloud apps reaches the model marked as data, but a model can still
  be misled. Check the passages for what matters, and read each card before you allow it.

??? info "More about the experimental setting"
    Your administrator can switch on **Experimental: development mode** for testing. With further settings it lets the
    agent read Whiteboard and Flow, create folders, copy, move and share files, and save drafts in outside workflow
    services. In Whiteboard and Flow the agent only reads. In a workflow service, it writes only new, inactive workflow
    drafts, also as a copy of an existing workflow. They carry an AI mark, and the agent starts no workflow. These tools are untested and may change. It is not meant for everyday work. Administrators who
    test it:
    [Test the experimental apps](experimental-apps.md). The
    [Product information](product-information.md) page describes it.
