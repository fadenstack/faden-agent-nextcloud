/**
 * The SDK's own tools that read only this chat's transcript and never open a Nextcloud resource.
 *
 * `read_result` (SDK 0.3.1-rc.4) reads back an earlier result of this conversation, one the history now carries cut or as
 * a preview. The SDK takes only this session's own call ids (OWASP ASVS 5.0 V8, authorization at the object level).
 *
 * The scope narrows the model's tools to the Nextcloud tools its policy allows. These tools are outside that policy, so
 * they pass the narrowing and the scope's per-tool check, and they still count in the turn's budget. The SDK's other
 * reserved tools (`find_tool`, the skill tools, `web_search`) are not enabled in this app, and they stay narrowed.
 */
export const TRANSCRIPT_TOOLS: ReadonlySet<string> = new Set(['read_result'])

/** The tools the model is offered under a scope: those the scope allows, and the transcript tools. */
export function scopedModelTools<T extends { name: string }>(tools: readonly T[] | undefined, allows: (name: string) => boolean): T[] | undefined {
	return tools?.filter((tool) => TRANSCRIPT_TOOLS.has(tool.name) || allows(tool.name))
}
