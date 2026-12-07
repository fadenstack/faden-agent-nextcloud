# Test the experimental apps

For administrators. **Experimental: development mode** in the app's settings opens tools for more Nextcloud apps and
for workflow engines. They are meant for testing only: untested, not part of the release, and they may change. This
page says how to test them without putting your organisation's work at risk.

## What to know first

- **The apps:** Deck, Tables, Collectives, Forms, Notes, Bookmarks, Whiteboard and Flow, the workflow engines Windmill
  and n8n, and reading agent files. Development mode also opens file tools: creating folders, and copying, moving and
  sharing files.
- **No AI marks.** Apart from the Windmill and n8n workflow drafts, what the agent writes with these tools carries no
  AI mark. Do not publish or pass on what they write as if it carried a mark.
- **Content can reach other people.** A Forms submission can notify the form's owner, Bookmarks lets Nextcloud fetch
  the saved address, a Deck card can be assigned to someone, and a Windmill or n8n run does whatever its workflow is
  built to do.
- Each change still waits for the person's approval on its card.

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

    A section has `enabled` (`true` or `false`), `collections` (what the agent may use, 1 to 8 values, see the table
    below), `sourceClass` (`standard`, or `protected` for special categories of personal data) and `writesEnabled`
    (`true` lets the agent propose changes). An example for Notes, reading and proposing changes in each person's own
    notes. It holds only Notes: keep every section you read, such as Calendar's.

    ```sh
    occ config:app:set fadenstack_agent provider_policy --value='{"version":1,"notes":{"enabled":true,"collections":["personal"],"sourceClass":"standard","writesEnabled":true}}'
    occ config:app:set fadenstack_agent provider_reads_enabled --value=1
    occ config:app:set fadenstack_agent provider_writes_enabled --value=1
    ```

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
| Agent files (`agentfile`) | File numbers; reading only |

The file tools have their own values, each set to `1`: `folder_create_enabled` for creating folders, and
`files_mutations_enabled` for copying, moving and sharing files read-only. Copying, moving and sharing also need a
`scope_policy` of your own that lists `nc_files_copy`, `nc_files_move` and `nc_files_share_readonly`; see the
[administrator guide](https://github.com/fadenstack/faden-agent-nextcloud/blob/main/docs/admin-guide.md).

The versions the tools were checked against: Collectives 4.7.1, Forms 5.4.1, Notes 6.1.0, Bookmarks 17.0.0,
Whiteboard 2.1.2 and Flow (workflowengine 3.0.0) on Nextcloud 35.0.2; Windmill 1.841.0 and n8n 2.43.8. For Deck and
Tables, no version is recorded.

## What can go wrong

- **Changes that cannot be taken back:** a Forms submission, a deleted Tables row, a deleted Flow rule, and a Windmill
  or n8n run. Deleting a Collectives page moves it to Nextcloud's trash.
- **No Undo.** Undo and Redo cover only the text files the agent writes. In these apps, change things back in the app
  itself, or with its trash or versions where it has them.
- **Content reaches other people or services**, as listed under [What to know first](#what-to-know-first).
- **No AI marks**, apart from the Windmill and n8n workflow drafts.
- **HTTP on localhost:** development mode also accepts a Fadenstack server address over HTTP on localhost.
- **The AI marks on files can be switched off:** in development mode, `file_provenance_enabled` set to `0` turns them
  off. Leave it unset.

## Switch it off

1. Turn off **Experimental: development mode**, or run `occ config:app:set fadenstack_agent development --value=0`.
   The tools of these apps are gone from the next page load; the apps under **Other Nextcloud apps** keep working.
2. Remove what you added:
    - the sections of these apps from `provider_policy` (write the document back without them);
    - `folder_create_enabled`, `files_mutations_enabled` and `file_provenance_enabled`, each with
      `occ config:app:delete fadenstack_agent <name>`.

    Then save the settings page once: it sets the read and change switches to match the apps that remain.
3. Take the tools out of the test agent, or stop using it.

What stays: what the agent wrote in these apps stays there, without AI marks. People's workflow-engine keys stay
stored; disabling or removing the app erases them, together with its action journal (`occ app:remove --keep-data`
keeps both).

## Report what you find

- A bug: as an issue in the app's repository, <https://github.com/fadenstack/faden-agent-nextcloud/issues>, without
  personal data.
- A security problem: report it as [Fadenstack's support page](https://fadenstack.com/support/) says, never in a public
  issue.
