# Mail and Talk copilot

Open Mail or a Talk conversation, then open **Fadenstack Agent** from the header.
The native app stays on the left and chat stays on the right. Sign in with your
Fadenstack account; enterprise SSO is optional. Your Nextcloud session determines
which native accounts and rooms you can access. Nextcloud passwords and Mail
connection credentials are never sent to Fadenstack.

An administrator must enable the pilot provider and configure its account/room
scope. The published agent must also allow its tools. New providers are disabled by
default.

The agent works with these versions of Mail and Talk, from 0.2.0-beta.3:

| App | Versions | Nextcloud |
|---|---|---|
| Mail | 5.13.1 and later 5.13 versions | 32 to 35 |
| Talk | 23.0.15 and later 23.0 versions | 33 |
| Talk | 24.0.9 and later 24.0 versions | 34 |
| Talk | 25.0.7 and later 25.0 versions | 35 |

With any other version, the agent has no tools for that app. The app's card under
**Other Nextcloud apps** on the settings page then says so. The app checks the version
on the server at each call (`lib/Providers/NativeAppVersions.php`). It also reads each
draft and message back after saving or sending it, and reports an error when a mark is
missing.

| Tool | What it does | Approval / history |
|---|---|---|
| `nc_mail_read` | List scoped accounts/mailboxes; read up to 20 recent messages or one bounded message/draft | Read; leaves messages unread |
| `nc_mail_save_draft` | Save or update an unsent native draft | Individual approval; audit only |
| `nc_mail_send_draft` | Read the actual persisted draft, show its final contents, then send | Individual approval; no Undo |
| `nc_talk_read` | Read current members and up to 50 recent messages | Read; does not update read markers or presence |
| `nc_talk_send_message` | Send a message or reply in an authorized room | Individual approval; no Undo |

## Review before sending

Ask the assistant to read the scoped Mail account and prepare a draft. Saving a
draft never sends it. To send, ask it to read that persisted draft and send it
after approval. Check **From, To, Cc, Bcc, subject, body and attachments** in the
approval card. **Deny** makes no change.
Only that card's **Allow** button authorizes the action. Typing “Approved” in chat
does not grant native approval.

![Review the native Mail send](screenshots/mail-send-review.png)

A confirmed Mail receipt means **SMTP accepted**. It does not guarantee recipient
delivery. Native editors can race with the assistant: the card discloses native
last-write-wins behavior. Observed changes invalidate the preview, but this is not
a lock against another editor.

![SMTP acceptance and native Sent view](screenshots/mail-smtp-accepted.png)

For Talk, provide the room token from its `/call/<token>` URL when naming a room.
Check the room, member audience, message and reply parent. Normal native Talk
notifications can occur. The assistant observes Talk's existing history view;
it does not open a competing conversation session.

![Talk message and reply in the native conversation](screenshots/talk-reply.png)

## AI line and AI marks

Mail drafts and Talk messages the agent writes carry what Fadenstack's Outlook
agent puts on them. Nextcloud decides this before the approval card, so the card
shows the text that is saved or sent.

- **The AI line** is the first line, then an empty line: "This message was drafted
  with AI on behalf of {name}." in the person's Nextcloud language (English, German,
  French, Spanish or Simplified Chinese), with their display name. A Mail draft gets
  it when it has no recipients yet, an address that cannot be read, or anyone
  (To, Cc or Bcc) outside the organisation. Every Talk message the agent writes gets
  it. It is put in once: text that already holds it in any of the five languages
  keeps its own. The person can delete it from a draft in Mail; the marks stay.
- **Inside the organisation** are the domains the administrator lists in
  `organisation_domains` (a JSON array, such as `["example.com", "example.org"]`) and
  the Mail account's own domain, with their subdomains.
- **Marks** go on text the agent wrote (edit kinds `generated`, `rewritten`,
  `summarised`): Mail's own AI flag (the `X-AI-Generated: 1` header, on the draft and
  on the sent mail) and a record the organisation's Fadenstack server signs from the
  text's hash. A mail carries the record's id in its HTML part (`data-ai-generated`
  and a `title`, "AI-generated" and the id); the plain-text part has no id. A Talk
  message carries it as its `referenceId` (`faden-` and the id), which every
  participant's Talk client receives with the message and does not show.
  Translations, corrections, formatting and extracts get no marks and, in Mail, no
  line. The agent says which kind its text is; for a correction it names the text
  it corrected, and the browser compares the two with the SDK's classifier (a
  correction is a small change; anything more counts as rewritten).
- **Sending a draft** checks the line again for the final recipients. When the draft
  is AI-written (Mail's flag, a mark or the line) and someone outside now receives
  it, the line goes in before sending, and the card shows it. To send without it,
  send from Mail itself.

## Scope "personal"

Instead of account IDs or room tokens, an administrator can scope Mail or Talk to
`personal`: each person's own Mail accounts (not accounts delegated to them) or the
Talk conversations they are a member of. Nextcloud resolves it from the signed-in
person's current lists. Mail read then lists those accounts; Talk read still needs
a conversation's token, and there is no list of conversations for the agent.

## Stop, drafts and inspection

The working overlay's **Stop** button uses the same Stop path as chat. It prevents
further agent dispatch. It cannot retract an email or message already accepted
by the native app. An interrupted Mail operation can leave an identifiable draft
or unscheduled outbox entry. **Agent actions → Inspect outcome** shows recorded
steps and known native identifiers without resending anything. Partial or unknown
completion is never a reason to repeat a send automatically.

Finish or cancel native edits before asking for a mutation. Dirty or unknown
editors require an explicit handoff/reload; the assistant preserves their contents.
An unsent chat draft remains in the composer during approved native updates.
If a message or a room read earlier in the chat changed, the chat goes on. The
next request leaves out its old text and tells the model it can read the source
again. The chat stops if you can no longer open an earlier source. It also stops
if who can see that source changed, or if the rules for the agent changed. The
panel then says why. A new chat goes on without that source.

![A native Mail draft stays visible and blocks an agent mutation](screenshots/mail-dirty-handoff.png)

On narrow screens, hide chat while editing in the native app. On desktop, Mail's
floating composer stays beside chat. Closing an editor alone does not prove its
changes were saved; use an explicit handoff/reload when the guard remains active.

Mail search covers the selected mailbox's latest 20-message window. The MIME
reader accepts at most 384 KiB raw messages, 64 KiB text/HTML bodies and 20
attachments of at most 256 KiB each. Signed/encrypted messages, aliases, inline
attachments, unsupported reply/receipt headers and attachments whose native copy
would change bytes require the native Mail editor. HTML previews are inert text.
Mail/Talk actions have an audit trail, without conflict-safe Undo or Redo.

## Administrator rollback

To stop new provider work, set `provider_writes_enabled` to `0`, or set the
Mail/Talk section's `enabled` to `false` while retaining its configured collections.
Keep the installed reader and background jobs so authorized audit and inspection
remain available. Re-enabling requires fresh previews; effects are never replayed.
Do not downgrade app files over newer journal data. A binary downgrade requires a
compatible reader or a consistent backup and a plan for effects already performed.
