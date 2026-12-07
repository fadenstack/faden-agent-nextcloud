# Test the experimental apps

For administrators. **Experimental: development mode** in the app's settings opens tools for more Nextcloud apps and
for workflow engines. They are meant for testing only: untested, not part of the release, and they may change. In
those apps the agent only reads; in a workflow service it writes only new, inactive workflow drafts (also as a copy of
an existing workflow), which carry an AI mark, and starts no workflow. This page says how to test them without putting your organisation's work at risk.

## What to know first

- **The apps:** Deck, Tables, Collectives, Forms, Notes, Bookmarks, Whiteboard and Flow, the workflow engines Windmill
  and n8n, and reading agent files. Development mode also opens file tools: creating folders, and copying, moving and
  sharing files.
- **Reading only.** In Deck, Tables, Collectives, Forms, Notes, Bookmarks, Whiteboard and Flow the agent reads and
  changes nothing, whatever you set.
- **Workflow engines: new drafts only.** In Windmill and n8n the agent can save a new, inactive workflow draft, also
  as a copy of a workflow the person can read. Each draft carries a signed AI mark. The agent starts no workflow; a
  person can still run a saved draft by hand in Windmill or n8n.
- **What the agent reads goes to your Fadenstack server and its model**, as with the other apps.
- **Sharing gives another person access.** The share tool shares a file read-only with one person.
- Each draft and each change to files still waits for the person's approval on its card.

## Where to test

- On a separate test Nextcloud, with test accounts and test data. Never on the Nextcloud your organisation works in.
- Take a backup or a snapshot of the test Nextcloud first.
- Use a test agent on your Fadenstack server, not the agent your organisation uses.

## Set it up

1. **On your Fadenstack server**, publish a test agent whose definition adds the tools of the apps you test. The
   recommended agent definition for this app does not contain them. In the test Nextcloud's settings, enter that
   agent's identifier under **Published agent identifier**.
2. **In Nextcloud**, under **Administration settings → Additional settings → Fadenstack Agent**, turn on
   **Experimental: development mode** and save, or run `occ config:app:set fadenstack_agent development --value=1`.
3. **For each app**, with `occ`. The settings page shows only the apps under **Other Nextcloud apps** and refuses the
   others. All apps share one setting, `provider_policy`: a JSON document with one section per app, and the settings
   page writes its own apps' sections into it. So read it first, add your sections, and write the whole document back:

    ```sh
    occ config:app:get fadenstack_agent provider_policy
    ```

    A section has `enabled` (`true` or `false`), `collections` (what the agent may read, 1 to 8 values, see the table
    below) and `sourceClass` (`standard`, or `protected` for special categories of personal data). An example for
    Notes, reading each person's own notes. It holds only Notes: keep every section you read, such as Calendar's.

    ```sh
    occ config:app:set fadenstack_agent provider_policy --value='{"version":1,"notes":{"enabled":true,"collections":["personal"],"sourceClass":"standard"}}'
    occ config:app:set fadenstack_agent provider_reads_enabled --value=1
    ```

    For workflow drafts, the Windmill or n8n section also has `"writesEnabled":true`, and
    `provider_writes_enabled` is set to `1`. Drafts also need a `scope_policy` of your own: its `tools` list
    `nc_windmill_draft` or `nc_n8n_draft`, its `destinationAudiences` hold `private`, and its `movements` hold
    `{"source":"standard","destination":"private"}`. For the other apps, `writesEnabled` changes nothing.

4. Reload the Nextcloud page. The agent offers the app's tools from then on.

| App | `collections` |
|---|---|
| Deck | Board numbers |
| Tables | Table numbers |
| Collectives | Collective numbers |
| Forms | Form numbers, or `personal` for the forms the person owns |
| Notes, Bookmarks | `personal`: the person's own notes or bookmarks |
| Whiteboard, Flow | `personal`, and nothing else |
| Windmill, n8n | The names of the engine connections you set up; see [workflow engines](https://github.com/fadenstack/faden-agent-nextcloud/blob/main/docs/workflow-engines.md) |
| Agent files (`agentfile`) | File numbers |

The file tools have their own values, each set to `1`: `folder_create_enabled` for creating folders, and
`files_mutations_enabled` for copying, moving and sharing files read-only. Copying, moving and sharing also need a
`scope_policy` of your own that lists `nc_files_copy`, `nc_files_move` and `nc_files_share_readonly`; see the
[administrator guide](https://github.com/fadenstack/faden-agent-nextcloud/blob/main/docs/admin-guide.md).

The versions the tools were checked against: Collectives 4.7.1, Forms 5.4.1, Notes 6.1.0, Bookmarks 17.0.0,
Whiteboard 2.1.2 and Flow (workflowengine 3.0.0) on Nextcloud 35.0.2; Windmill 1.841.0 and n8n 2.43.8. For Deck and
Tables, no version is recorded.

## What can go wrong

- **Drafts stay in the engine** until someone deletes them there. There is no Undo for a draft; delete it in Windmill
  or n8n.
- **A saved draft can be run by hand** in Windmill or n8n; what it then does is up to the workflow.
- **No Undo for files moved, copied or shared.** Undo and Redo cover only the text files the agent writes. Move a file
  back, delete a copy or end a share in Files.
- **HTTP on localhost:** development mode also accepts a Fadenstack server address over HTTP on localhost.
- **n8n OAuth:** a person can still connect n8n with OAuth, but it leads to no run in this release.

## Switch it off

1. Turn off **Experimental: development mode**, or run `occ config:app:set fadenstack_agent development --value=0`.
   The tools of these apps are gone from the next page load; the apps under **Other Nextcloud apps** keep working.
2. Remove what you added:
    - the sections of these apps from `provider_policy` (write the document back without them);
    - `folder_create_enabled` and `files_mutations_enabled`, each with
      `occ config:app:delete fadenstack_agent <name>`. A `file_provenance_enabled` value from an earlier version is
      no longer read; you can delete it the same way.

    Then save the settings page once: it sets the read and change switches to match the apps that remain.
3. Take the tools out of the test agent, or stop using it.

What stays: the drafts the agent saved stay in Windmill or n8n, with their AI mark, and folders, copies and shares
stay in Files. People's workflow-engine keys stay stored; disabling or removing the app erases them, together with its
action journal (`occ app:remove --keep-data` keeps both).

## Report what you find

- A bug: as an issue in the app's repository, <https://github.com/fadenstack/faden-agent-nextcloud/issues>, without
  personal data.
- A security problem: report it as [Fadenstack's support page](https://fadenstack.com/support/) says, never in a public
  issue.
