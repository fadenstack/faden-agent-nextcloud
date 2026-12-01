# Integration and pilot

The app connects to an enabled published agent with per-user access grants. It
never creates agents, publishes instructions, picks models or grants access.

`contracts/nextcloud-assistant.json` is the agent definition an administrator can
create on the Fadenstack server (the body `POST /api/agents` takes, as the server's
templates for Fadenstack's other apps). The application does not load it. It holds:

- the instructions for Files, Calendar, Tasks, Contacts, Mail and Talk, and the
  greeting and suggestions the app also sends in its manifest;
- the host tool contract for every tool this release can offer: reads as `read`,
  every change and every message as `destructive` with `approval: always`, so the
  server never lets Auto, a remembered approval or a grant skip a card;
- no model: the administrator picks one when creating the agent.

Each tool's class, approval, target and reason: [The recommended agent definition](agent-definition.md).

The contract only allows; the app offers an app's tools only when the administrator
turned that app on in Nextcloud ("Other Nextcloud apps"), and the sending tools only
with "Allow sending" and the person's "Send for me". Review the instructions before
publishing. Tools of the development-only apps are not in the contract; add them
for a test installation.

| Tool | Host class | Scope |
| --- | --- | --- |
| nc_get_selected_file | read | Included turn's fixed metadata |
| nc_get_file_metadata | read | Known searched or explicitly included resource |
| nc_search_files | read | Current user's native filename/metadata discovery |
| nc_search_in_file | read | Literal passages in a known or included document |
| nc_search_content | read | Optional indexed native Files provider; truthful unavailability |
| nc_read_file | read | Included file or known search result; current permission/revision |
| nc_list_folder | read | Included folder or file's parent; output ≤200 entries |
| nc_create_text_file | destructive | Individually approved .txt/.md creation |
| nc_update_text_file | destructive | Individually approved .txt/.md replacement with read ETag |

The write tools use the stricter SDK destructive class so Auto, remembered approvals
and contract downgrades cannot skip individual cards. A nonempty published contract
omitting a tool prevents offering it. On the first SDK connection, the server
automatically discovers the manifest's nine tools. Approve them through Fadenstack's
own discovery/governance interface, then reconnect to load the published policy.
No manual tool-schema entry is needed. An empty contract in this SDK means
unclassified tools requiring approval. SDK
manifests/events contain schemas and operational counts, not documents or credentials.

## CORS and certificates

Browser SDK requests use `credentials: omit`, memory bearer tokens, rejected
redirects and only the configured origin. Allow exact Nextcloud origins on both
`/api` and `/v1`: `http://localhost:8090`, optionally `http://localhost:8088` in this
dev stack. Permit OPTIONS, GET, POST, PUT, DELETE and Authorization, Content-Type,
X-Faden-Tool-Mode, X-Faden-Events, X-Faden-Conversation-Id and X-Faden-Turn-Id headers.
Streaming responses need the same allowed-origin header and no proxy buffering.
Do not use a wildcard or enable cross-origin cookie credentials.

The inspected gateway provides `tls_edge_cors_origins`; the backend does not install
CORS middleware. Gateway configuration alone cannot enable SDK login/token refresh.
Use a reviewed backend configuration or scoped reverse-proxy CORS policy while
preserving existing cookie CSRF protections.

The pilot edge now permits the exact development origins only on SDK login/token
routes and `/v1/agents/nextcloud-agent`. Twenty-two live HTTPS/CORS/CSRF checks
passed on 13 October 2026, including excluded origins/admin routes, authenticated
access requirements, cookie CSRF and retained HSTS/nosniff headers. Browser sign-in
and a real PDF summary also succeeded. See [deployment](pilot-network.md).

Application requests retain certificate validation. The public organization CA was
obtained over existing verified SSH, its identity/fingerprint checked, and added to
this Windows user's trusted roots. No private key was copied. The public CA copy
is ignored by Git and excluded from the app package.

## Mandatory live acceptance

Resolve CORS/CA trust, connect once, approve the discovered tools in Fadenstack,
publish the policy and reconnect. Sign in through the drawer, select a text PDF,
verify its composer chip is included, and summarize
it. Verify streaming and a usable source link. Request a Markdown summary, inspect
the target/full replacement, allow once, and open the actual result. Repeat with
Deny, a stale update and the second user's unauthorized source ID/context. Record
completion only after the complete live scenario succeeds.

The search acceptance scenario is documented in [the search guide](search.md).
Use the two dated synthetic supplier fixtures, discover the latest authorized
contract, verify the 30-day termination passage, then approve a Markdown summary
in the deliberately included current folder. No additional RAG service is used.
