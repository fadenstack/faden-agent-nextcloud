import { describe, expect, it, vi } from 'vitest'
import type { ToolCallContext } from '@fadenstack/agents'
import { nextcloudTools } from '../../src/integrations/nextcloud/tools.ts'
import type { ToolHost } from '../../src/integrations/nextcloud/tools.ts'

/**
 * nc_search_files for small models (F3 of the browser test on 18 Dec): a model that asked for one result, newest first,
 * took a miss for "the file does not exist". The tool asks for at least 10, and its description says how to go on.
 */
function searchTool() {
	const search = vi.fn(async () => ({ kind: 'nextcloud-search-results', results: [], partial: false }))
	const host = { search, recordResult: vi.fn() } as unknown as ToolHost
	const tool = nextcloudTools(host).find((item) => item.name === 'nc_search_files')!
	return { search, tool }
}
const call = (signal: AbortSignal) => ({ callId: 'search-call', signal }) as unknown as ToolCallContext

describe('nc_search_files', () => {
	it.each([
		[1, 10],
		[9, 10],
		[10, 10],
		[25, 25],
		[50, 50],
	])('asks the search for %i as %i results', async (asked, sent) => {
		const { search, tool } = searchTool()
		const signal = new AbortController().signal
		await tool.invoke({ query: 'plan.md', sort_by: 'modified', sort_direction: 'desc', limit: asked }, call(signal))
		// The call id goes with the search: a file it found that changes later is left out of the chat's next request.
		expect(search).toHaveBeenCalledWith({ query: 'plan.md', sort_by: 'modified', sort_direction: 'desc', limit: sent }, signal, 'search-call')
	})
	it('leaves the limit to the server when the model gives none', async () => {
		const { search, tool } = searchTool()
		const signal = new AbortController().signal
		await tool.invoke({ query: 'plan.md' }, call(signal))
		expect(search).toHaveBeenCalledWith({ query: 'plan.md' }, signal, 'search-call')
	})
	it('tells the model how to find a file by name and what a partial result means', () => {
		const { tool } = searchTool()
		expect(tool.description).toContain('To find a file by its name, put the name in query and use sort_by relevance or name, not the newest first.')
		expect(tool.description).toContain('For latest/recent files use sort_by modified and sort_direction desc, never call this relevance.')
		expect(tool.description).toContain('partial: true means there may be more matches: search on with next_cursor when the result has one, or narrow the query.')
		expect(tool.description).toContain('Never conclude from a partial result that a file is missing.')
		const limit = (tool.parameters as { properties: Record<string, { minimum?: number, maximum?: number, description?: string }> }).properties.limit!
		expect([limit.minimum, limit.maximum, limit.description]).toEqual([1, 50, 'Fewer than 10 counts as 10.'])
	})
})
