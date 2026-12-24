# Get started

To use the agent, your Nextcloud administrator installs the app and connects it to your organisation's Fadenstack
server, and the Fadenstack administrator gives you access to the agent. Then you open Files and sign in once per
visit.

![The Files top bar with the Fadenstack button, left of the notifications](images/start/top-bar.png)

## What you need

- A Nextcloud account on a Nextcloud 31 to 35 server where the administrator has installed and enabled the app.
- A Fadenstack account on your organisation's Fadenstack server, with access to the agent your administrator
  connected. The administrator gives it in the Fadenstack console (see
  [Agents and add-ins](../../administer/agents.md)).
- A current browser. The agent runs in the Nextcloud page; nothing is installed on your computer.

## Open the agent

1. Open **Files** in Nextcloud.
2. Select the Fadenstack button in the top bar.

The panel opens on the right. The first time in each visit it asks you to sign in: see [Sign in](sign-in.md).

You can also open it from a file: open a file's **Actions** menu and select **Ask Fadenstack**. The file is then
already included for your next message. In the full-screen Text editor, the button in the title bar opens the same
panel.

## The licence

The app is free software under the GNU Affero General Public License, version 3 or later (AGPL-3.0-or-later). You
can use it without paying for it. Your organisation's Fadenstack server and the models it offers are your
organisation's own. Its source code is at
[github.com/fadenstack/faden-agent-nextcloud](https://github.com/fadenstack/faden-agent-nextcloud): open the settings
(the gear in the panel's header) and select **Source code (AGPL-3.0)**.

## For administrators: install and connect the app {#install}

The Nextcloud administrator does this once for everyone.

1. In Nextcloud, open **Apps**, find **Fadenstack Agent** and select **Download and enable**.
2. Open **Administration settings**, then **Additional settings**, and find **Fadenstack Agent**.
3. Turn on **Enable integration**.
4. In **Fadenstack server origin**, enter your Fadenstack server's address, such as
   `https://ai.example.internal`. It must start with `https://`.
5. In **Published agent identifier**, enter the agent that the Fadenstack administrator published for Nextcloud.
6. Select **Save**. People reload their open Nextcloud pages to use the new settings.

![The Fadenstack Agent section in Additional settings: the switch Enable integration, Fadenstack server origin, Published agent identifier, the switch Experimental: development mode (off) with its warning, and Save](images/start/admin-settings.png)

### Set up the agent on your server {#agent}

On the Fadenstack server, the administrator creates the agent from the app's agent definition,
[contracts/nextcloud-agent.json](https://github.com/fadenstack/faden-agent-nextcloud/blob/main/contracts/nextcloud-agent.json), picks the model and publishes it. The definition brings the
agent's instructions and its tool contract: every change and every message needs the person's approval, whatever the
tool mode. Each release of the app also carries the file as `nextcloud-agent-<version>.json`, with its SHA-256.
The administrator then gives people access to the agent and allows the Nextcloud address to call the server from
the browser.

After the update to Nextcloud app 0.3.0, the administrator imports the definition again. It now has 41 tools.

### Other Nextcloud apps {#other-apps}

The agent works in Files. Under **Other Nextcloud apps** on the same settings page, the Nextcloud administrator can
also let it work in Calendar, Tasks, Contacts, Mail and Talk, and let it read Notes, Deck, Bookmarks, Forms, Tables and
Collectives. Everything there is off until it is turned on.

![Other Nextcloud apps in the administration settings: a card each for Calendar, Tasks and Contacts with the switches to read and to propose changes, the calendars, task lists or address books, and Normal or Protected data](images/start/reads-en-top.png)

- For each app: **The agent may read in …**, and separately **The agent may propose changes in …**. Each change still
  waits for the person's approval.
- The collections: calendars, task lists and address books by their name in each person's account (for example
  `personal` or `contacts`). For Mail and Talk, `personal` means each person's own accounts and conversations.
- **Kind of data**: **Normal**, or **Protected** for special categories of data, only with a Fadenstack server set up
  for them.
- For Mail and Talk, **Allow sending** lets the agent send a mail or post a Talk message for people who turn on
  **Send for me** in their panel. Each message still waits for their Allow.
- **Your organisation's mail domains**: a mail the agent writes to anyone outside them starts with a line saying that
  it was drafted with AI.
- **Requirement:** these apps work through Nextcloud's own interfaces at its own address, `overwrite.cli.url` in
  `config.php`. It must be an HTTPS address that the Nextcloud server itself can reach. Otherwise the agent cannot
  open these apps, and says so.
- **Versions of Mail and Talk:** the agent works with Mail 5.13.1 and later 5.13 versions. It works with Talk from
  23.0.15, 24.0.9 and 25.0.7, and with later versions of the same line (23.0, 24.0, 25.0). When another version is
  installed, the app's card says so and names the supported versions. The agent cannot work in that app then.

![Other Nextcloud apps, second part: the cards for Mail and Talk, each with Allow sending and personal, and in the Mail card the organisation's mail domains](images/start/other-apps-sending.png)

??? info "More about the administrator's settings"
    - Each person's access to Nextcloud always comes from their own Nextcloud session. The app stores no
      administrator password and no shared account.
    - **Experimental: development mode** is off by default. It is for testing only, never for production. See
      [Product information](product-information.md), and before you test it,
      [Test the experimental apps](experimental-apps.md).
    - Development mode unlocks tools for Whiteboard and Flow, where the agent only reads, and file tools that create
      folders and copy, move or share files.
    - It also unlocks outside workflow services. There the agent writes only new, inactive drafts with an AI mark, and
      starts no workflow.
    - Disabling or removing the app erases its records of the agent's changes and the keys people stored for outside
      workflow services (see [Your data](your-data.md)). The organisation's settings stay. To remove the app and keep
      them, use `occ app:remove --keep-data fadenstack_agent`.

### Apps the agent only reads {#reading-apps}

Notes, Deck, Bookmarks, Forms, Tables and Collectives have one switch each: **The agent may read in …**. There is no
switch for changes. The update to Nextcloud app 0.3.0 switches these apps off, also those that development mode
had turned on.

![Further down: the cards for Notes, Deck, Bookmarks and Forms, each marked Read only, with the switch to read and personal in the field](images/start/reads-en-notes.png)

![At the end: the cards for Forms, Tables and Collectives, each marked Read only, and the Save button](images/start/reads-en-forms.png)

- In the field under the switch, enter `personal` for what each person can see in that app. For Deck, Tables and
  Collectives, you can narrow it with board, table or collective IDs, separated by commas.
- **Kind of data** works as for the other apps.
- A rule that limits the agent to one folder in Files does not limit Notes or Collectives. They have their own switch.
- **Versions:** when another version is installed, the card shows **Version not supported**, and the agent does not
  work in that app. "From" means up to the next major version.
    - Notes: 5.0.2 or later 5.0, and from 6.1.0
    - Deck: 1.16.9, 1.17.8, 1.18.7 or 1.19.0, or later in the same line
    - Bookmarks: from 16.2.8 in 16.2, and from 17.0.0 in 17.0
    - Forms: from 5.3.11
    - Tables: 1.0.10 or later 1.0, and from 2.4.0
    - Collectives: from 4.7.1

## When it does not work

| You see | What to do |
|---|---|
| **Ask your administrator to configure and enable Fadenstack Agent in Additional settings.** | The app is installed but not connected yet. Your Nextcloud administrator completes the steps above |
| No Fadenstack button in the top bar | The app is not enabled for you. Ask your Nextcloud administrator |
| **Connection unavailable** in **Assistant details** | The Fadenstack server address in Nextcloud's settings is not valid. Ask your Nextcloud administrator |

More in [When it does not work](troubleshooting.md).
