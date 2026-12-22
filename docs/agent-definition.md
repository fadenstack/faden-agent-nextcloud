# The recommended agent definition

`contracts/nextcloud-agent.json` is the agent an administrator creates on the Fadenstack server for this app (the
body `POST /api/agents` takes; each release attaches it as `nextcloud-agent-<version>.json` with its SHA-256). It
names no model: the administrator picks one. The app never loads the file; [Integration](integration.md) says how
it is used.

## Approval levels

| Setting | Value | Why |
|---|---|---|
| `default_level` | `ask` | A conversation starts by asking before every change. |
| `max_level` | `auto` | Auto may run reads without a card; never Bypass in a shipped file. |
| `grant_classes` | `read, write` | A grant never covers a destructive tool. |
| `standing`, `max_grant_minutes` | not set | The SDK's and the organisation's defaults. |
| `server_tools` | `[]` (none) | The app works only through its own Nextcloud tools. Left out, the server offers the model every tool it has (MCP servers, knowledge, attachments): a longer request and tools the app does not govern. |
| `local_mcp_mode`, `local_skills_mode` | `disable` | The app uses no local MCP servers and no skills. |
| `local_mcp_plain_http` | `deny` | Deny by default. |

## Tools

Every change and every message is `destructive` with approval `always`: a card before each one, in Auto too, and
never covered by a grant or a remembered approval. The app classes these tools as destructive as well; the stricter
side wins. Reads follow the conversation's level. A target names the argument that holds the place a call acts on,
so a grant covers a call only inside its places.

The four History tools (`nc_actions_*`) also pin their schema (`schema_sha256`, the SDK's hash of
`contracts/history-tools.json`): a person starts Undo and Redo from the History directly, and the server runs a direct
command only with a pinned schema.

| Tool | Class | Approval | Target | Reason |
|---|---|---|---|---|
| `nc_get_selected_file` | read | by level | - | Reads the file the person included this turn. |
| `nc_get_file_metadata` | read | by level | `/resource_id` (document) | Reads one known file's details. |
| `nc_search_files` | read | by level | - | Finds files the person can already see. |
| `nc_search_in_file` | read | by level | `/resource_id` (document) | Reads passages of one known file. |
| `nc_search_content` | read | by level | - | Searches Nextcloud's own content index, within the person's rights. |
| `nc_read_file` | read | by level | `/resource_id` (document) | Reads one known file. |
| `nc_list_folder` | read | by level | - | Lists the included folder; reads no file contents. |
| `nc_files_organize_read` | read | by level | `/resource_id` (folder) | Lists a folder tree (administrator opt-in). |
| `nc_files_shares_read` | read | by level | `/resource_id` (document) | Shows who a file is shared with (administrator opt-in). |
| `nc_create_text_file` | destructive | always | `/resource_id` (folder) | Writes a new file in the person's name. |
| `nc_update_text_file` | destructive | always | `/resource_id` (document) | Replaces a file's text. |
| `nc_actions_undo` | destructive | always | - | Changes a file back. |
| `nc_actions_redo` | destructive | always | - | Applies a change again. |
| `nc_actions_reconcile` | destructive | always | - | Records the outcome of an interrupted change. |
| `nc_actions_revalidate` | destructive | always | - | Records a file's current revision for a settled change. |
| `nc_calendar_list` | read | by level | - | Lists the calendars the administrator allowed. |
| `nc_calendar_read` | read | by level | `/resource_id` (folder) | Reads a date window of one calendar; private entries stay hidden. |
| `nc_calendar_create` | destructive | always | `/calendarId` (folder) | Adds an event others with access to the calendar see. |
| `nc_calendar_patch` | destructive | always | `/calendarId` (folder) | Changes an event. |
| `nc_calendar_delete` | destructive | always | `/calendarId` (folder) | Deletes an event. |
| `nc_tasks_read` | read | by level | `/calendarId` (folder) | Reads one task list. |
| `nc_tasks_create` | destructive | always | `/calendarId` (folder) | Adds a task. |
| `nc_tasks_patch` | destructive | always | `/calendarId` (folder) | Changes a task. |
| `nc_tasks_delete` | destructive | always | `/calendarId` (folder) | Deletes a task. |
| `nc_contacts_list` | read | by level | - | Lists the address books the administrator allowed. |
| `nc_contacts_find` | read | by level | - | Finds a contact by name. |
| `nc_contacts_read` | read | by level | `/bookId` (folder) | Reads one address book or contact. |
| `nc_contacts_create` | destructive | always | `/bookId` (folder) | Adds a contact. |
| `nc_contacts_patch` | destructive | always | `/bookId` (folder) | Changes a contact. |
| `nc_contacts_delete` | destructive | always | `/bookId` (folder) | Deletes a contact. |
| `nc_mail_read` | read | by level | - | Reads the person's own mail; no target, so a grant never covers it. |
| `nc_mail_save_draft` | destructive | always | - | Writes a draft in the person's mailbox, with recipients. |
| `nc_mail_send_draft` | destructive | always | - | Sends mail to other people; cannot be called back. Also needs Allow sending and Send for me. |
| `nc_talk_read` | read | by level | - | Reads a conversation the person is in; no target, so a grant never covers it. |
| `nc_talk_send_message` | destructive | always | - | Posts to other people; cannot be called back. Also needs Allow sending and Send for me. |
| `nc_notes_read` | read | by level | - | Lists the person's notes; reads one note's text by its ID. |
| `nc_deck_read` | read | by level | - | Lists the person's boards; reads a board's lists and cards, or one card by its ID. |
| `nc_bookmarks_read` | read | by level | - | Lists the person's bookmarks, 50 per page, and searches them. |
| `nc_forms_read` | read | by level | - | Lists the person's forms and those shared with them; reads a form's questions, not its answers. |
| `nc_tables_read` | read | by level | - | Lists the person's tables; reads a table's columns and rows. |
| `nc_collectives_read` | read | by level | - | Lists the person's collectives; reads a collective's page titles and a page's text. |

Notes, Deck, Bookmarks, Forms, Tables and Collectives are read only: the contract has their read tools and none of
their change tools. The tools of the development-only apps (Whiteboard, Flow, Windmill, n8n, agent files) are not in
the contract either. Add these, or the change tools of the six apps, only for a test installation.
