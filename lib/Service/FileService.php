<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Service;

use OCA\FadenstackAgent\History\FilesHistoryPlan;
use OCA\FadenstackAgent\History\FilesHistoryPlanner;
use OCA\FadenstackAgent\History\JournalIdentity;
use OCA\FadenstackAgent\History\JournalResource;
use OCA\FadenstackAgent\History\JournalService;
use OCA\FadenstackAgent\History\VerifiedReadback;
use OCA\FadenstackAgent\Identity\VerifiedCloudPrincipal;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCP\App\IAppManager;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Node;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\ServerVersion;
use OCP\Share\IManager;
use OCP\Share\IShare;

class FileService {
	public const MAX_TEXT_BYTES = 2097152;
	public const MAX_PDF_BYTES = 10485760;
	public const MAX_WRITE_BYTES = 262144;
	private const KEY = 'fadenstack_agent.state';
	private ?VerifiedCloudPrincipal $principal = null;
	private string $cloudToken = '';

	public function __construct(
		private IRootFolder $root,
		private IUserSession $users,
		private ISession $session,
		private IURLGenerator $urls,
		private Configuration $config,
		private IMountManager $mounts,
		private JournalService $journal,
		private ScopePolicy $scope,
		private FilesHistoryPlanner $history,
		private IAppManager $apps,
		private IManager $shares,
		private ServerVersion $version,
		private FileProvenance $fileProvenance,
		private SendForMe $sendForMe,
		private Settings $sharedAi,
	) {
	}

	public function journalIdentity(): JournalIdentity {
		$state = $this->state();
		$binding = hash('sha256', json_encode([$state['binding'], $this->config->get(), $this->scope->configStamp(), $this->config->historyEnabled(), $this->config->fileProvenanceEnabled()], JSON_THROW_ON_ERROR));
		return $this->principal === null ? new JournalIdentity($this->uid(), JournalIdentity::nativeScope(), $binding)
			: $this->pairedHistoryIdentity($this->principal);
	}

	/** Request-local only; the controller supplies a freshly verified server profile. */
	public function bindCloudPrincipal(VerifiedCloudPrincipal $principal): void {
		$this->principal = $principal;
	}

	public function bindCloudToken(#[\SensitiveParameter] string $token): void {
		$this->cloudToken = $token;
	}

	public function pairedHistoryIdentity(VerifiedCloudPrincipal $principal): JournalIdentity {
		$state = $this->state();
		// Durable private history survives app/policy upgrades. Current native policy
		// and configuration still invalidate tickets and previews, not ownership.
		$scope = hash('sha256', 'nextcloud-files-paired-history-v1');
		$binding = hash('sha256', json_encode([$state['binding'], $this->config->get(), $this->scope->configStamp(), $this->config->historyEnabled(), $this->config->fileProvenanceEnabled()], JSON_THROW_ON_ERROR));
		return JournalIdentity::forPrincipal($this->uid(), $scope, $binding, $principal);
	}

	private function assertProposalIdentity(array $proposal): void {
		$identity = $this->journalIdentity();
		if (($proposal['identityScope'] ?? null) !== $identity->scopeHash || ($proposal['identitySession'] ?? null) !== $identity->sessionHash) {
			throw new Problem('The account, device, profile or scope changed. Review a new proposal.', 409);
		}
	}

	private function prepareJournal(array $proposal, Folder $folder, Node $node): array {
		$reference = 'parent:' . $folder->getId() . '/name:' . $proposal['filename'];
		$recovery = null;
		if ($proposal['operation'] === 'update') {
			$grant = $this->scope->describeNode($node, 'history');
			// Do not infer historical protection from today's filename/classification.
			// Broader/protected-input snapshots require a separate lineage handler.
			if ($grant['sourceClass'] === 'standard' && $grant['audience'] === 'private'
				&& ($this->identity()['scopePolicy']['sourceClasses'] ?? []) === ['standard']) {
				$recovery = JournalResource::PRIVATE_TEXT_RECOVERY;
			}
		}
		$resource = new JournalResource('files', $reference, ($proposal['operation'] === 'create' ? 'folder:' . $folder->getId() : 'file:' . $node->getId()), $recovery);
		return $this->journal->prepare($this->journalIdentity(), $resource, $proposal['operation'] === 'create' ? 'nc_create_text_file' : 'nc_update_text_file',
			['operation' => $proposal['operation'], 'filename' => $proposal['filename'], 'content' => $proposal['content'], 'sourceClass' => $this->scope->describeNode($node, 'history')['sourceClass']],
			['operation' => $proposal['operation'] === 'create' ? 'delete_created_file' : 'update', 'content' => $proposal['before']],
			['parentId' => $folder->getId(), 'parentPath' => $this->root->getUserFolder($this->uid())->getRelativePath($folder->getPath()), 'fileId' => $proposal['operation'] === 'create' ? null : $node->getId(),
				'expectedEtag' => $proposal['expectedEtag'], 'beforeHash' => $proposal['before'] === null ? null : hash('sha256', $proposal['before']),
				'afterHash' => hash('sha256', $proposal['content'])]);
	}

	/** Legacy internal typed preview. Public paired recovery goes through HistoryService. */
	public function prepareHistory(string $actionId, string $direction): FilesHistoryPlan {
		return $this->history->prepare($this->journalIdentity(), $actionId, $direction);
	}

	private function uid(): string {
		$user = $this->users->getUser();
		if ($user === null) {
			throw new Problem('Sign in to Nextcloud.', 401);
		}
		return $user->getUID();
	}

	private function state(): array {
		$uid = $this->uid();
		$state = $this->session->get(self::KEY);
		if (!is_array($state) || ($state['user'] ?? '') !== $uid) {
			$state = ['user' => $uid, 'binding' => bin2hex(random_bytes(32)), 'contexts' => [], 'proposals' => [], 'receipts' => []];
			$this->session->set(self::KEY, $state);
		}
		return $state;
	}

	public function identity(): array {
		$s = $this->state();
		$config = $this->config->get();
		// The address the panel's text goes to: the Fadenstack server, or the AI service with shared AI.
		$destination = $this->config->activeDestination();
		$policy = $destination !== '' ? $this->scope->getPolicy($s['user'], $destination) : null;
		return ['userId' => $s['user'], 'binding' => $s['binding'], ...$config, 'scopePolicy' => $policy, 'fileProvenanceEnabled' => $this->config->fileProvenanceEnabled(), 'historyEnabled' => $this->config->historyEnabled(), 'filesReadsEnabled' => $this->config->filesReadsEnabled(), 'folderCreateEnabled' => $this->config->folderCreateEnabled(), 'providerReadsEnabled' => $this->config->anyProviderReadsEnabled(), 'providerSections' => $policy === null ? [] : $this->config->providerSections(), 'filesMutationsEnabled' => $this->config->filesMutationsEnabled(),
			// "Send for me (preview)": the panel's settings item shows when the administrator allows sending in Mail or Talk.
			'sendForMe' => $this->sendForMe->state(),
			// Server mode or shared AI; with shared AI, the AI service the administrator chose (never the key).
			'aiMode' => $this->config->mode(), 'sharedAi' => $this->sharedAi->panelView(),
			// The person's time zone for the model's sense of "tomorrow at 10" (empty: the browser's own is used).
			'timeZone' => $this->config->userTimeZone($s['user'])];
	}

	/**
	 * Session and an active configuration. Server mode: the server's check, unchanged. With shared AI, writes stay closed
	 * apart from this check: SharedAiGate, the write switches, the read-only scope policy and the DAV guards.
	 */
	public function check(string $binding): void {
		$this->checkSession($binding);
		$this->config->requireActive();
	}

	/** Native cleanup only: revoking an own-session proposal needs no active cloud configuration. */
	public function checkSession(string $binding): void {
		$s = $this->state();
		if (!$binding || !hash_equals($s['binding'], $binding)) {
			throw new Problem('The Nextcloud session changed. Reload and sign in again.', 401);
		}
	}

	private function node(int $id): Node {
		if ($id < 1) {
			throw new Problem('Invalid file identifier.');
		}
		$nodes = $this->root->getUserFolder($this->uid())->getById($id);
		foreach ($nodes as $node) {
			if ($node->isReadable()) {
				return $node;
			}
		}
		throw new Problem('The file is unavailable or you do not have permission.', 404);
	}

	private function metadata(Node $n, string $purpose = 'metadata'): array {
		$grant = $this->scope->describeNode($n, $purpose);
		$home = $this->root->getUserFolder($this->uid());
		return ['id' => $n->getId(), 'name' => $n->getName(), 'path' => $home->getRelativePath($n->getPath()),
			'mime' => $n->getMimetype(), 'size' => $n->getSize(), 'etag' => $n->getEtag(),
			'folder' => $n instanceof Folder, 'permissions' => $n->getPermissions(),
			'modified' => $n->getMtime(), 'created' => $n->getCreationTime(),
			'url' => $this->urls->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => $n->getId()]), 'agentScope' => $grant];
	}

	public function scopeResource(string $reference, string $purpose = 'metadata'): array {
		if ($purpose === 'shares') {
			$this->scope->assertFilesReadTool('nc_files_shares_read');
			$node = $this->filesReadNode($reference);
			$grant = $this->scope->describeNode($node, 'read');
			$this->assertShareInspection($node);
			return $grant;
		}
		return $this->scope->resolve($reference, $purpose);
	}

	public function scopeReference(string $requested = 'all'): string {
		return $this->scope->searchScope($requested);
	}
	public function indexedContentAllowed(): bool {
		return $this->scope->indexedContentAllowed();
	}

	public function boundedContentEnabled(): bool {
		if (!$this->config->boundedContentEnabled() || $this->version->getMajorVersion() !== 35) {
			return false;
		}
		try {
			$home = $this->root->getUserFolder($this->uid());
			$reference = $this->scope->searchScope();
			$folder = $reference === 'all' ? $home : $this->node((int)substr($reference, 16));
			if (!$folder instanceof Folder || !$folder->getStorage()->isLocal() || $folder->getStorage()->getId() !== $home->getStorage()->getId()
				|| ($folder->getId() !== $home->getId() && $this->mounts->findIn(rtrim($folder->getPath(), '/') . '/'))) {
				return false;
			}
			$this->scope->describeNode($folder, 'read', false);
			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	/** Local UTF-8 text only. No saved selection/context and no broader-scope index query. */
	public function boundedContent(string $query, int $limit, int $page): array {
		if (!$this->config->boundedContentEnabled()) {
			throw new Problem('Bounded native text search is disabled.', 403);
		}
		if ($this->version->getMajorVersion() !== 35) {
			throw new Problem('Bounded native text search is unavailable on this Nextcloud version.', 422);
		}
		if ($page !== 1) {
			throw new Problem('Bounded text search has one partial page. Narrow the configured source folder.', 422);
		}
		$home = $this->root->getUserFolder($this->uid());
		$reference = $this->scope->searchScope();
		$folder = $reference === 'all' ? $home : $this->node((int)substr($reference, 16));
		if (!$folder instanceof Folder || !$folder->getStorage()->isLocal() || $folder->getStorage()->getId() !== $home->getStorage()->getId()) {
			throw new Problem('Bounded text search requires a configured local home folder.', 422);
		}
		$this->scope->describeNode($folder, 'read', false);
		if ($folder->getId() !== $home->getId() && $this->mounts->findIn(rtrim($folder->getPath(), '/') . '/')) {
			throw new Problem('Bounded text search requires a local folder without nested mounts.', 422);
		}
		$candidates = $folder->search(new \OCA\FadenstackAgent\Files\BoundedTextQuery($this->users->getUser(), $folder->getId() === $home->getId()));
		$results = [];
		$bytes = 0;
		$examined = 0;
		$partial = count($candidates) > 100;
		foreach ($candidates as $node) {
			if (++$examined > 100 || count($results) >= $limit) {
				$partial = true;
				break;
			}
			try {
				if (!$node instanceof File || $node->getSize() > 1048576 || !$node->getStorage()->isLocal() || $node->getStorage()->getId() !== $home->getStorage()->getId()) {
					$partial = true;
					continue;
				}
				if ($bytes + $node->getSize() > 4194304) {
					$partial = true;
					break;
				}
				$this->scope->describeNode($node, 'read');
				$etag = $node->getEtag();
				$stream = $node->fopen('rb');
				if (!is_resource($stream)) {
					$partial = true;
					continue;
				}
				try {
					$body = stream_get_contents($stream, 1048577);
				} finally {
					fclose($stream);
				}
				if (!is_string($body) || strlen($body) > 1048576 || !mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0") || $node->getEtag() !== $etag) {
					$partial = true;
					continue;
				}
				$bytes += strlen($body);
				$position = mb_stripos($body, $query);
				if ($position !== false) {
					$results[] = ['file' => $this->metadata($node, 'read'), 'excerpt' => mb_substr($body, max(0, $position - 100), 600)];
				}
			} catch (\OCP\Files\NotFoundException|\OCP\Files\ForbiddenException|\OCP\Files\NotPermittedException|Problem) {
				$partial = true;
				continue;
			}
		}
		return ['available' => true, 'provider' => 'nextcloud-bounded-text', 'results' => $results, 'partial' => $partial, 'next_page' => null,
			'explanation' => 'Literal content matches in up to 100 authorized local UTF-8 text files (1 MiB each, 4 MiB total). PDFs, Office files, shared/external mounts, larger files and additional candidates are outside this scan. No ranked index or complete inventory is claimed.'];
	}

	/** Resolve every resource through the current user's tree, including shares. */
	public function resource(string $resourceId): array {
		if (!preg_match('/^nextcloud:files:([1-9][0-9]{0,14})$/D', $resourceId, $match)) {
			throw new Problem('Use a Nextcloud file resource ID, not a path or URL.');
		}
		return $this->metadata($this->node((int)$match[1]));
	}

	/**
	 * A file name search hit, checked as listing() checks a file: its name and details only when the agent may list it.
	 * A file whose class the rules do not allow is refused (403), so its name does not reach the AI. The file is not
	 * opened: a file shared without download permission is listed, and reading it stays refused. ASVS 5.0 V8.2.2.
	 */
	public function listed(string $resourceId): array {
		if (!preg_match('/^nextcloud:files:([1-9][0-9]{0,14})$/D', $resourceId, $match)) {
			throw new Problem('Use a Nextcloud file resource ID, not a path or URL.');
		}
		$node = $this->node((int)$match[1]);
		$this->scope->describeNode($node, 'read', false);
		return $this->metadata($node);
	}

	/** UI destination only; never introduces a source or destination permission. */
	public function workspaceTarget(string $resourceId): array {
		$file = $this->resource($resourceId);
		$node = $this->node($file['id']);
		return ['app' => 'files', 'collectionId' => (string)$node->getParent()->getId(), 'filename' => $file['name']];
	}

	public function assertContentAccess(string $resourceId): void {
		$file = $this->resource($resourceId);
		$n = $this->node($file['id']);
		$this->scope->describeNode($n, 'read');
		if (!$n instanceof File) {
			throw new Problem('Document contents require a file, not a folder.', 415);
		}
		// Opening through the active storage enforces wrappers such as access-control
		// rules too. No file bytes are read or returned by this authorization probe.
		$stream = $n->fopen('rb');
		if (!is_resource($stream)) {
			throw new Problem('You cannot read this document.', 403);
		}
		fclose($stream);
	}

	public function searchScope(string $scope): array {
		$scope = $this->scope->searchScope($scope);
		$path = '';
		$folder = $this->root->getUserFolder($this->uid());
		$id = $folder->getId();
		if ($scope !== 'all') {
			$file = $this->resource($scope);
			if (!$file['folder']) {
				throw new Problem('Search scope must be an accessible folder.');
			}
			$path = $file['path'];
			$id = $file['id'];
			$folder = $this->node($id);
		}
		// SearchDAV treats a relative scope as an already-decoded native tree path.
		// An absolute DAV URI uses Sabre's canonical URI decoder, including spaces,
		// Unicode and deployments below a webroot.
		// linkToRemote was introduced in Nextcloud 34. These public URL methods
		// also support our Nextcloud 31 baseline and installations below a webroot.
		$dav = $this->urls->getAbsoluteURL($this->urls->getWebroot() . '/remote.php/dav');
		return ['href' => rtrim($dav, '/') . '/files/' . rawurlencode($this->uid()) . implode('/', array_map('rawurlencode', explode('/', $path))), 'id' => $id,
			'can_page' => count($this->mounts->findIn(rtrim($folder->getPath(), '/') . '/')) === 0];
	}

	public function select(int $fileId): array {
		$n = $this->node($fileId);
		$s = $this->state();
		$id = bin2hex(random_bytes(24));
		$context = ['id' => $id, 'file' => $this->metadata($n),
			'parentId' => $n instanceof Folder ? $n->getId() : $n->getParent()->getId(), 'expires' => time() + 3600];
		$s['contexts'] = array_filter($s['contexts'], fn ($c) => $c['expires'] > time());
		$s['contexts'][$id] = $context;
		$s['contexts'] = array_slice($s['contexts'], -32, null, true);
		$this->session->set(self::KEY, $s);
		return $context;
	}

	private function context(string $id): array {
		$c = $this->state()['contexts'][$id] ?? null;
		if (!$c || $c['expires'] < time()) {
			throw new Problem('This file context expired. Select and include the file again.', 410);
		}
		return $c;
	}

	private function selected(string $id): Node {
		$c = $this->context($id);
		$n = $this->node($c['file']['id']);
		if ($n->getEtag() !== $c['file']['etag'] || $this->metadata($n)['path'] !== $c['file']['path']) {
			throw new Problem('The selected file changed. Select and include it again.', 409);
		}
		return $n;
	}

	private function bytes(File $f, int $limit): string {
		if ($f->getSize() > $limit) {
			throw new Problem('This file exceeds the supported size limit.', 413);
		}
		$stream = $f->fopen('rb');
		if (!is_resource($stream)) {
			throw new Problem('Could not read the file.', 422);
		}
		try {
			$bytes = stream_get_contents($stream, $limit + 1);
		} finally {
			fclose($stream);
		}
		if ($bytes === false || strlen($bytes) > $limit) {
			throw new Problem('This file exceeds the supported size limit.', 413);
		}
		return $bytes;
	}

	private function text(File $f, int $limit): string {
		if (!preg_match('/\.(txt|md|markdown|csv|json)$/iD', $f->getName())) {
			throw new Problem('Supported documents: UTF-8 TXT, Markdown, CSV, JSON and text PDF. This format is unsupported.', 415);
		}
		$text = $this->bytes($f, $limit);
		if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
			throw new Problem('The document must contain UTF-8 text.', 415);
		}
		return $text;
	}

	public function read(string $contextId): array {
		$n = $this->selected($contextId);
		$this->scope->describeNode($n, 'read');
		if (!$n instanceof File) {
			throw new Problem('Use folder listing for a folder.', 415);
		}
		$text = $this->text($n, self::MAX_TEXT_BYTES);
		$this->selected($contextId); // detect changes during the read
		$s = $this->state();
		$s['contexts'][$contextId]['readEtag'] = $n->getEtag();
		$s['contexts'][$contextId]['readStorageEtag'] = $n->getStorage()->getETag($n->getInternalPath());
		$this->session->set(self::KEY, $s);
		$length = mb_strlen($text, 'UTF-8');
		return ['file' => $this->metadata($n), 'text' => mb_substr($text, 0, 50000, 'UTF-8'),
			'partial' => $length > 50000, 'totalCharacters' => $length, 'processedCharacters' => min($length, 50000)];
	}

	public function pdf(string $contextId): string {
		$n = $this->selected($contextId);
		$this->scope->describeNode($n, 'read');
		if (!$n instanceof File || $n->getMimetype() !== 'application/pdf') {
			throw new Problem('This is not a PDF document.', 415);
		}
		$bytes = $this->bytes($n, self::MAX_PDF_BYTES);
		$this->selected($contextId);
		return $bytes;
	}

	public function listing(string $contextId): array {
		$c = $this->context($contextId);
		$folder = $this->node($c['parentId']);
		if (!$folder instanceof Folder) {
			throw new Problem('The folder is unavailable.', 404);
		}
		$this->scope->describeNode($folder, 'read', false);
		$files = [];
		$partial = false;
		foreach ($folder->getDirectoryListing() as $n) {
			try {
				$this->scope->describeNode($n, 'read', false);
			} catch (Problem $error) {
				if (!in_array($error->status, [403, 404], true)) {
					throw $error;
				}
				$partial = true;
				continue;
			}
			if (count($files) >= 200) {
				$partial = true;
				break;
			}
			$files[] = $this->metadata($n);
		}
		return ['folder' => $this->metadata($folder), 'files' => $files, 'partial' => $partial];
	}

	public function organizeRead(string $resourceId = '', ?string $expectedRevision = null): array {
		$this->scope->assertFilesReadTool('nc_files_organize_read');
		$node = $this->filesReadNode($resourceId);
		if (!$node instanceof Folder) {
			throw new Problem('Folder organization read requires a folder, not a file.', 415);
		}
		$this->scope->describeNode($node, 'read');
		if ($expectedRevision !== null && $expectedRevision !== '' && $node->getEtag() !== $expectedRevision) {
			throw new Problem('The folder revision changed. Inspect the folder before continuing.', 409);
		}
		$home = $this->root->getUserFolder($this->uid());
		$entries = [];
		$partial = false;
		$bytes = 0;
		foreach ($node->getDirectoryListing() as $child) {
			try {
				// Metadata also requires processing/classification approval, before disclosure.
				$this->scope->describeNode($child, 'read', false);
			} catch (Problem $error) {
				if (!in_array($error->status, [403, 404], true)) {
					throw $error;
				}
				$partial = true;
				continue;
			}
			if (count($entries) >= 100) {
				$partial = true;
				break;
			}
			$entry = [
				'resourceId' => 'nextcloud:files:' . $child->getId(),
				'filename' => $child->getName(),
				'etag' => $child->getEtag(),
				'folder' => $child instanceof Folder,
				'size' => $child->getSize(),
				'modified' => $child->getMtime(),
				'permissions' => $child->getPermissions(),
				'href' => $this->urls->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => $child->getId()]),
			];
			$bytes += strlen(json_encode($entry, JSON_THROW_ON_ERROR));
			if ($bytes > 65536) {
				$partial = true;
				break;
			}
			$entries[] = $entry;
		}
		$relPath = $home->getRelativePath($node->getPath());
		return [
			'directory' => '/' . ltrim($relPath, '/'),
			'resourceId' => 'nextcloud:files:' . $node->getId(),
			'etag' => $node->getEtag(),
			'entries' => $entries,
			'partial' => $partial,
		];
	}

	public function sharesRead(string $resourceId, ?string $expectedRevision = null): array {
		$this->scope->assertFilesReadTool('nc_files_shares_read');
		$node = $this->filesReadNode($resourceId);
		$this->scope->describeNode($node, 'read');
		if ($expectedRevision !== null && $expectedRevision !== '' && $node->getEtag() !== $expectedRevision) {
			throw new Problem('The resource revision changed. Inspect the resource before continuing.', 409);
		}
		$this->assertShareInspection($node);
		$home = $this->root->getUserFolder($this->uid());
		$sanitized = [];
		$seenIds = [];
		$bytes = 0;
		$current = $node;
		for ($depth = 0; $depth < 16; $depth++) {
			if ($current->getId() === $home->getId()) {
				break;
			}
			foreach ([IShare::TYPE_USER, IShare::TYPE_GROUP, IShare::TYPE_LINK] as $type) {
				// Public, bounded API. onlyValid=false avoids its expired-share deletion side effect.
				foreach ($this->shares->getSharesBy($this->uid(), $type, $current, false, 51, 0, false) as $share) {
					$id = $share->getId();
					if (!ctype_digit($id) || isset($seenIds[$id])) {
						continue;
					}
					$seenIds[$id] = true;
					$expiration = $share->getExpirationDate();
					$entry = [
						'id' => (int)$id, 'shareType' => $type,
						'shareWith' => $type === IShare::TYPE_LINK ? 'public-link' : $share->getSharedWith(),
						'shareWithDisplayName' => $type === IShare::TYPE_LINK ? 'Public link' : $share->getSharedWithDisplayName(),
						'permissions' => $share->getPermissions(),
						'path' => '/' . ltrim($home->getRelativePath($node->getPath()), '/'),
						'expiration' => $expiration?->format(\DateTimeInterface::ATOM),
						'inherited' => $depth > 0,
					];
					$bytes += strlen(json_encode($entry, JSON_THROW_ON_ERROR));
					if (count($sanitized) >= 50 || $bytes > 65536) {
						break 3;
					}
					$sanitized[] = $entry;
				}
			}
			// A shared node's getParent() can point into the owner's physical tree.
			// Resolve ancestry only through the recipient's visible user folder.
			$relative = $home->getRelativePath($current->getPath());
			if (!is_string($relative)) {
				throw new Problem('The share ancestry changed. Inspect the resource again.', 409);
			}
			$parentPath = dirname(ltrim($relative, '/'));
			if ($parentPath === '.' || $parentPath === '' || $parentPath === '/') {
				break;
			}
			$parent = $home->get($parentPath);
			if (!$parent instanceof Folder || !$parent->isReadable()) {
				throw new Problem('The share ancestry is unavailable.', 404);
			}
			$current = $parent;
		}
		// This deliberately does not claim a complete ACL inventory across all share providers.
		return ['resourceId' => $resourceId, 'etag' => $node->getEtag(), 'shares' => $sanitized, 'complete' => false,
			'coverage' => 'Current-user user/group/public-link shares, including expired and inherited shares; up to 50 records and 16 ancestor levels. Other providers and shares initiated by other users are excluded.'];
	}

	private function filesReadNode(string $resourceId): Node {
		if (!preg_match('/^nextcloud:files:([1-9][0-9]{0,14})$/D', $resourceId, $match)) {
			throw new Problem('Use a Nextcloud file resource ID, not a path or URL.');
		}
		return $this->node((int)$match[1]);
	}

	private function assertShareInspection(Node $node): void {
		if (!$this->apps->isEnabledForUser('files_sharing', $this->users->getUser())) {
			throw new Problem('The Nextcloud sharing app is unavailable.', 503);
		}
		if ($node->getOwner()?->getUID() !== $this->uid() && ($node->getPermissions() & Constants::PERMISSION_SHARE) === 0) {
			throw new Problem('Permission denied to inspect shares for this resource.', 403);
		}
	}

	public static function filename(string $name): void {
		if ($name !== trim($name) || strlen($name) > 200
			|| preg_match('/[\x00-\x1f\x7f\/\\\\:<>"|?*]/', $name)
			|| $name === '' || $name[0] === '.' || !preg_match('/\.(txt|md)$/iD', $name)) {
			throw new Problem('Use a simple .txt or .md filename without a path or reserved characters.');
		}
	}

	public static function folderName(string $name): void {
		if ($name !== trim($name) || strlen($name) < 1 || strlen($name) > 255 || mb_strlen($name, 'UTF-8') > 100
			|| preg_match('/[\x00-\x1f\x7f\/\\\\:<>"|?*]/', $name)
			|| $name === '.' || $name === '..'
			|| !mb_check_encoding($name, 'UTF-8')) {
			throw new Problem('Use a valid folder name of 1–100 characters without path separators or special characters.');
		}
	}

	/** Call after flushing a guarded stream, before releasing its native write lock. */
	public static function updateStreamMetadata(File $file): void {
		$storage = $file->getStorage();
		$path = $file->getInternalPath();
		// The updater propagates the actual size delta and parent metadata. Its
		// scanner may reuse an ETag for same-second local writes, so explicitly
		// rescan this one file without reuse while our exclusive lock is held.
		$storage->getUpdater()->update($path);
		if ($storage->getScanner()->scanFile($path, 0, -1, null, false) === null) {
			throw new Problem('The saved metadata could not be confirmed. Inspect the file before retrying.', 409);
		}
	}

	public function propose(string $contextId, string $operation, string $filename, string $content, string $expectedEtag, string $editKind = '', string $readerTextSha256 = ''): array {
		if (strlen($content) > self::MAX_WRITE_BYTES || !mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
			throw new Problem('The replacement must be UTF-8 text of at most 256 KiB.', 413);
		}
		$c = $this->context($contextId);
		$n = $this->selected($contextId);
		$folder = $this->node($c['parentId']);
		if (!$folder instanceof Folder) {
			throw new Problem('Invalid destination.', 404);
		}
		$before = null;
		if ($operation === 'create') {
			$this->scope->assertMovement($n, $folder);
			self::filename($filename);
			if (!$folder->isCreatable()) {
				throw new Problem('You cannot create files in this folder.', 403);
			}
			if ($folder->nodeExists($filename)) {
				throw new Problem('A file with this name already exists.', 409);
			}
		} elseif ($operation === 'update') {
			$this->scope->assertMovement($n, $n);
			if (!$n instanceof File || !$n->isUpdateable()) {
				throw new Problem('You cannot update this file.', 403);
			}
			$filename = $n->getName();
			self::filename($filename);
			if (!$expectedEtag || ($c['readEtag'] ?? '') !== $expectedEtag || $n->getEtag() !== $expectedEtag) {
				throw new Problem('Read the current file before proposing an update.', 409);
			}
			$before = $this->text($n, self::MAX_WRITE_BYTES);
			$this->selected($contextId);
		} else {
			throw new Problem('Unsupported operation.');
		}
		$rawContent = $content;
		$kind = $editKind !== '' ? $editKind : ($operation === 'create' ? 'generated' : 'rewritten');
		$allowed = $operation === 'create' ? ['generated', 'summarised', 'translated'] : ['rewritten', 'corrected', 'summarised', 'translated'];
		if (!in_array($kind, $allowed, true)) {
			throw new Problem('Unsupported file edit kind.');
		}
		$mark = null;
		if ($this->config->fileProvenanceEnabled()) {
			if ($this->principal === null || $this->cloudToken === '') {
				throw new Problem('Reload the page and sign in before preparing a marked file.', 401);
			}
			// Native classification is deliberately conservative until a certified
			// shared classifier is available here: a changed correction stays marked.
			$effectiveKind = $kind === 'corrected' && $content !== $before ? 'rewritten' : $kind;
			$mark = $this->fileProvenance->prepare($content, $filename, $effectiveKind, $this->cloudToken, $readerTextSha256 !== '' ? $readerTextSha256 : null);
			$mark['filename'] = $filename;
			$mark['tool'] = $operation === 'create' ? 'nc_create_text_file' : 'nc_update_text_file';
			$content = $mark['content'];
		}
		$p = ['id' => bin2hex(random_bytes(24)), 'contextId' => $contextId, 'operation' => $operation,
			'filename' => $filename, 'content' => $content, 'before' => $before, 'expectedEtag' => $expectedEtag,
			'originalContent' => $rawContent, 'editKind' => $kind, 'provenancePlan' => $mark,
			'expectedStorageEtag' => $operation === 'update' ? ($c['readStorageEtag'] ?? null) : null,
			'folderId' => $folder->getId(), 'target' => rtrim($this->root->getUserFolder($this->uid())->getRelativePath($folder->getPath()), '/') . '/' . $filename,
			'expires' => time() + 600, 'approved' => false];
		$identity = $this->journalIdentity();
		$p['identityScope'] = $identity->scopeHash;
		$p['identitySession'] = $identity->sessionHash;
		$s = $this->state();
		$s['proposals'] = array_filter($s['proposals'], fn ($p) => $p['expires'] > time());
		if (count($s['proposals']) >= 10) {
			throw new Problem('Too many pending proposals. Wait for them to expire.', 429);
		}
		$s['proposals'][$p['id']] = $p;
		$this->session->set(self::KEY, $s);
		return $p;
	}

	private function proposal(string $id): array {
		$p = $this->state()['proposals'][$id] ?? null;
		if (!$p || $p['expires'] < time()) {
			throw new Problem('The proposal expired or was already consumed.', 410);
		}
		return $p;
	}

	/** Own native session only. Never retracts or relabels a consumed/dispatched proposal. */
	public function cancel(string $id, #[\SensitiveParameter] string $token = ''): array {
		$s = $this->state();
		$p = $s['proposals'][$id] ?? null;
		unset($s['proposals'][$id]);
		$this->session->set(self::KEY, $s);
		if (isset($p['provenancePlan'])) {
			$this->fileProvenance->notWritten($p['provenancePlan'], $token);
		}
		return ['cancelled' => true];
	}

	public function approve(string $id): array {
		$p = $this->proposal($id);
		$this->assertProposalIdentity($p);
		$this->selected($p['contextId']);
		$s = $this->state();
		$s['proposals'][$id]['approved'] = true;
		$this->session->set(self::KEY, $s);
		return ['approved' => true];
	}

	public function commit(string $id, int $createProtocol = 0): array {
		$p = $this->proposal($id);
		$this->assertProposalIdentity($p);
		if (!$p['approved']) {
			throw new Problem('This operation requires explicit approval.', 403);
		}
		if ($p['operation'] === 'create' && $createProtocol !== 1) {
			throw new Problem('Reload the Nextcloud page to load the updated file-creation client. No file was created.', 409);
		}
		$s = $this->state();
		unset($s['proposals'][$id]); // one attempt, including failed attempts
		$this->session->set(self::KEY, $s);
		if (isset($p['provenancePlan'])) {
			$this->fileProvenance->assertCurrent($p['provenancePlan'], $this->cloudToken);
		}
		$n = $this->selected($p['contextId']);
		$folder = $this->node($p['folderId']);
		if (!$folder instanceof Folder || ($n instanceof File && $n->getParent()->getId() !== $folder->getId())) {
			throw new Problem('The destination changed.', 409);
		}
		if ($p['operation'] === 'create') {
			$this->scope->assertMovement($n, $folder);
			if (!$folder->isCreatable()) {
				throw new Problem('You cannot create files in this folder.', 403);
			}
			if ($folder->nodeExists($p['filename'])) {
				throw new Problem('A file with this name already exists.', 409);
			}
			$journal = $this->prepareJournal($p, $folder, $n);
			$parent = $this->metadata($folder, 'write');
			$base = '/files/' . rawurlencode($this->uid()) . '/' . implode('/', array_map('rawurlencode', explode('/', trim($parent['path'], '/'))));
			$base = rtrim($base, '/') . '/';
			$s = $this->state();
			$s['receipts'] = array_filter($s['receipts'] ?? [], fn ($r) => $r['expires'] > time());
			if (count($s['receipts']) >= 10) {
				throw new Problem('Too many unfinished creations. Wait for them to expire.', 429);
			}
			$s['receipts'][$p['id']] = ['folderId' => $folder->getId(), 'folderPath' => $parent['path'], 'filename' => $p['filename'],
				'provenancePlan' => $p['provenancePlan'] ?? null,
				'hash' => hash('sha256', $p['content']), 'expires' => time() + 600, 'journal' => $journal,
				'identityScope' => $p['identityScope'], 'identitySession' => $p['identitySession']];
			$this->session->set(self::KEY, $s);
			// From this point a client may dispatch the native conditional PUT. Never
			// infer that an interrupted/missing finish call means the file was not saved.
			$this->journal->markDispatched($this->journalIdentity(), $journal['id'], $journal['ticket']);
			// Native DAV owns atomic If-None-Match creation, storage hooks and locks.
			return ['kind' => 'dav-create', 'receiptId' => $p['id'], 'dav_path' => $base . rawurlencode($p['filename']),
				'parent_resource_id' => 'nextcloud:files:' . $parent['id'], 'parent_path' => $parent['path'], 'parent_etag' => $parent['etag'], 'content' => $p['content']];
		} else {
			$this->scope->assertMovement($n, $n);
			if (!$n instanceof File || !$n->isUpdateable()) {
				throw new Problem('You cannot update this file.', 403);
			}
			$journal = $this->prepareJournal($p, $folder, $n);
			$dispatched = false;
			// r+ acquires Nextcloud's exclusive write lock without truncating the file.
			// A separate Node::lock followed by putContent would conflict with its internal lock upgrade.
			try {
				$stream = $n->fopen('r+');
				if (!is_resource($stream)) {
					throw new Problem('This storage does not support guarded text updates.', 422);
				}
				try {
					$etag = $n->getStorage()->getETag($n->getInternalPath());
					if ($this->node($n->getId())->getEtag() !== $p['expectedEtag'] || $etag !== ($p['expectedStorageEtag'] ?? $p['expectedEtag'])) {
						throw new Problem('Another user changed the file. Read it again; no changes were saved.', 409);
					}
					if (!stream_get_meta_data($stream)['seekable'] || !rewind($stream)) {
						throw new Problem('This storage does not support guarded text updates.', 422);
					}
					$current = stream_get_contents($stream, self::MAX_WRITE_BYTES + 1);
					if (!is_string($current) || !hash_equals(hash('sha256', $p['before']), hash('sha256', $current))) {
						throw new Problem('Another user changed the file. Read it again; no changes were saved.', 409);
					}
					if (!rewind($stream)) {
						throw new Problem('This storage does not support guarded text updates.', 422);
					}
					$this->journal->markDispatched($this->journalIdentity(), $journal['id'], $journal['ticket']);
					$dispatched = true;
					if (!ftruncate($stream, 0)) {
						throw new Problem('The storage could not complete the write. Inspect the file before retrying.', 500);
					}
					$offset = 0;
					while ($offset < strlen($p['content'])) {
						$written = fwrite($stream, substr($p['content'], $offset));
						if ($written === false || $written === 0) {
							throw new Problem('The storage could not complete the write. Inspect the file before retrying.', 500);
						}
						$offset += $written;
					}
					if (!fflush($stream)) {
						throw new Problem('The storage could not complete the write. Inspect the file before retrying.', 500);
					}
					// fopen's node hooks run before stream changes. Refresh the native
					// cache through its public updater before releasing the write lock.
					self::updateStreamMetadata($n);
				} finally {
					fclose($stream); // Releases Nextcloud's write lock.
				}
			} catch (\Throwable $error) {
				if ($dispatched) {
					$this->journal->finish($this->journalIdentity(), $journal['id'], $journal['ticket'], 'unknown');
				} else {
					$this->journal->abort($this->journalIdentity(), $journal['id'], $journal['ticket']);
				}
				throw $error;
			}
			$result = $this->node($n->getId());
			if (!$result instanceof File || !hash_equals(hash('sha256', $p['content']), hash('sha256', $this->bytes($result, self::MAX_WRITE_BYTES)))) {
				$this->journal->finish($this->journalIdentity(), $journal['id'], $journal['ticket'], 'unknown');
				throw new Problem('The saved result could not be confirmed. Inspect the file before retrying.', 409);
			}
			$this->journal->finish($this->journalIdentity(), $journal['id'], $journal['ticket'], 'verified', new VerifiedReadback($result->getStorage()->getETag($result->getInternalPath())));
		}
		$marks = isset($p['provenancePlan']) ? $this->fileProvenance->saved($p['provenancePlan'], $result->getId(), $p['content'], $this->cloudToken) : null;
		return ['operation' => $p['operation'], 'file' => $this->metadata($this->node($result->getId()), 'write'), 'actionId' => $journal['id'], 'provenance' => $marks,
			'provider' => ['app' => 'files', 'collectionId' => (string)$result->getParent()->getId(), 'filename' => $result->getName()]];
	}

	public function finishCreate(string $receiptId): array {
		$s = $this->state();
		$r = $s['receipts'][$receiptId] ?? null;
		if (!$r || $r['expires'] < time()) {
			throw new Problem('Creation receipt expired or was already consumed.', 410);
		}
		$this->assertProposalIdentity($r);
		unset($s['receipts'][$receiptId]);
		$this->session->set(self::KEY, $s);
		$folder = $this->node($r['folderId']);
		if (!$folder instanceof Folder || $this->root->getUserFolder($this->uid())->getRelativePath($folder->getPath()) !== $r['folderPath']) {
			throw new Problem('The destination folder changed. No success is claimed.', 409);
		}
		$file = $folder->get($r['filename']);
		if (!$file instanceof File || !$file->isReadable() || !hash_equals($r['hash'], hash('sha256', $this->bytes($file, self::MAX_WRITE_BYTES)))) {
			$this->journal->finish($this->journalIdentity(), $r['journal']['id'], $r['journal']['ticket'], 'unknown');
			throw new Problem('The created content changed or the write was incomplete. No success is claimed.', 409);
		}
		$resource = new JournalResource('files', 'parent:' . $folder->getId() . '/name:' . $r['filename'], 'file:' . $file->getId());
		$this->journal->finish($this->journalIdentity(), $r['journal']['id'], $r['journal']['ticket'], 'verified', new VerifiedReadback($file->getStorage()->getETag($file->getInternalPath()), $resource));
		$marks = isset($r['provenancePlan']) ? $this->fileProvenance->saved($r['provenancePlan'], $file->getId(), $this->bytes($file, self::MAX_WRITE_BYTES), $this->cloudToken) : null;
		return ['operation' => 'create', 'file' => $this->metadata($file, 'write'), 'actionId' => $r['journal']['id'], 'provenance' => $marks,
			'provider' => ['app' => 'files', 'collectionId' => (string)$file->getParent()->getId(), 'filename' => $file->getName()]];
	}

	public function proposeFolder(string $resourceId = '', string $name = '', ?string $expectedRevision = null, string $clientRequestId = ''): array {
		$this->scope->assertFolderCreateTool();
		if ($clientRequestId !== '' && !preg_match('/^request-[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $clientRequestId)) {
			throw new Problem('Invalid folder preview request identifier.');
		}
		$state = $this->state();
		if (($state['folderCancellationOverflow'] ?? 0) > time()) {
			throw new Problem('Too many preview cancellations. Wait up to ten minutes before starting another preview.', 429);
		}
		if ($clientRequestId !== '' && ($state['folderCancellations'][$clientRequestId] ?? 0) > time()) {
			throw new Problem('This folder preview request was cancelled. Start a new request.', 410);
		}
		if (!preg_match('/^nextcloud:files:([1-9][0-9]{0,14})$/D', $resourceId, $match)) {
			throw new Problem('Use a Nextcloud file resource ID, not a path or URL.');
		}
		$folder = $this->node((int)$match[1]);
		if (!$folder instanceof Folder) {
			throw new Problem('Folder creation requires an explicitly chosen folder, not a file.', 415);
		}
		self::folderName($name);
		if ($expectedRevision !== null && $expectedRevision !== '' && $folder->getEtag() !== $expectedRevision) {
			throw new Problem('The folder revision changed. Inspect the folder before continuing.', 409);
		}
		if (!$folder->isCreatable() || ($folder->getPermissions() & Constants::PERMISSION_CREATE) === 0) {
			throw new Problem('You cannot create folders in this destination.', 403);
		}
		$this->scope->assertMovement($folder, $folder);
		if ($folder->nodeExists($name)) {
			throw new Problem('A folder or file with this name already exists.', 409);
		}
		$home = $this->root->getUserFolder($this->uid());
		$parentPath = $home->getRelativePath($folder->getPath());
		$targetPath = rtrim('/' . ltrim($parentPath, '/'), '/') . '/' . $name;

		$id = bin2hex(random_bytes(24));
		$identity = $this->journalIdentity();
		$executionReady = $this->config->folderCreateEnabled() && $this->config->folderDispatchSupported();
		$p = [
			'id' => $id,
			'toolName' => 'nc_files_create_folder',
			'resourceId' => $resourceId,
			'folderId' => $folder->getId(),
			'name' => $name,
			'parentEtag' => $folder->getEtag(),
			'expectedRevision' => $expectedRevision ?? $folder->getEtag(),
			'parentPath' => '/' . ltrim($parentPath, '/'),
			'target' => $targetPath,
			'expires' => time() + 600,
			'approved' => false,
			'executionReady' => $executionReady,
			'clientRequestId' => $clientRequestId,
			'identityScope' => $identity->scopeHash,
			'identitySession' => $identity->sessionHash,
		];
		$s = $this->state();
		$s['folderProposals'] = array_filter($s['folderProposals'] ?? [], fn ($item) => ($item['expires'] ?? 0) > time());
		if (count($s['folderProposals']) >= 10) {
			throw new Problem('Too many pending proposals. Wait for them to expire or cancel them.', 429);
		}
		$s['folderProposals'][$id] = $p;
		$this->session->set(self::KEY, $s);
		return $p;
	}

	public function folderProposal(string $id): array {
		$p = $this->state()['folderProposals'][$id] ?? null;
		if (!$p || ($p['expires'] ?? 0) <= time()) {
			throw new Problem('The folder proposal expired or was already consumed.', 410);
		}
		return $p;
	}

	public function cancelFolder(string $id): array {
		if ($id === '' || strlen($id) > 128 || !preg_match('/^[a-zA-Z0-9-]+$/D', $id)) {
			throw new Problem('Invalid folder cancellation identifier.');
		}
		$s = $this->state();
		$s['folderCancellations'] = array_filter($s['folderCancellations'] ?? [], fn ($expires) => $expires > time());
		if (preg_match('/^request-[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id)) {
			if (count($s['folderCancellations']) < 100 || isset($s['folderCancellations'][$id])) {
				$s['folderCancellations'][$id] = time() + 600;
			} else {
				// Never evict a live cancellation and accidentally revive a delayed preview.
				$s['folderCancellationOverflow'] = time() + 600;
			}
		}
		$s['folderProposals'] = array_filter($s['folderProposals'] ?? [], fn ($item) => ($item['expires'] ?? 0) > time());
		$s['folderProposals'] = array_filter($s['folderProposals'], fn ($item) => ($item['clientRequestId'] ?? '') !== $id);
		if (isset($s['folderProposals'][$id])) {
			unset($s['folderProposals'][$id]);
		}
		$s['folderReceipts'] = array_filter($s['folderReceipts'] ?? [], fn ($item) => ($item['expires'] ?? 0) > time());
		if (isset($s['folderReceipts'][$id])) {
			unset($s['folderReceipts'][$id]);
		}
		$this->session->set(self::KEY, $s);
		return ['cancelled' => true];
	}

	public function approveFolder(string $id): array {
		$this->scope->assertFolderCreateTool();
		$p = $this->folderProposal($id);
		$this->assertProposalIdentity($p);
		$folder = $this->node($p['folderId']);
		if (!$folder instanceof Folder || $folder->getEtag() !== $p['parentEtag']) {
			throw new Problem('The destination folder changed. Review a new proposal.', 409);
		}
		$s = $this->state();
		$s['folderProposals'][$id]['approved'] = true;
		$this->session->set(self::KEY, $s);
		return ['approved' => true];
	}

	public function commitFolder(string $id, int $folderProtocol = 0): array {
		$this->scope->assertFolderCreateTool();
		$p = $this->folderProposal($id);
		$this->assertProposalIdentity($p);
		if (!$p['approved']) {
			throw new Problem('This operation requires explicit approval.', 403);
		}
		$s = $this->state();
		unset($s['folderProposals'][$id]); // one attempt, including failed attempts
		$this->session->set(self::KEY, $s);

		$folder = $this->node($p['folderId']);
		if (!$folder instanceof Folder) {
			throw new Problem('The destination is no longer a folder.', 409);
		}
		$home = $this->root->getUserFolder($this->uid());
		$parentPath = '/' . ltrim($home->getRelativePath($folder->getPath()), '/');
		if (isset($p['parentPath']) && $parentPath !== $p['parentPath']) {
			throw new Problem('The destination folder moved. No folder was created.', 409);
		}
		if ($folder->getEtag() !== $p['parentEtag']) {
			throw new Problem('The destination folder changed. No folder was created.', 409);
		}
		$this->scope->assertMovement($folder, $folder);
		if (!$folder->isCreatable() || ($folder->getPermissions() & Constants::PERMISSION_CREATE) === 0) {
			throw new Problem('You cannot create folders in this destination.', 403);
		}
		if ($folder->nodeExists($p['name'])) {
			throw new Problem('A folder or file with this name already exists.', 409);
		}

		if ($folderProtocol === 1 && $this->config->folderCreateEnabled() && $this->config->folderDispatchSupported()) {
			$parentMetadata = $this->metadata($folder, 'write');
			$base = '/files/' . rawurlencode($this->uid()) . '/' . implode('/', array_map('rawurlencode', explode('/', trim($parentMetadata['path'], '/'))));
			$base = rtrim($base, '/') . '/';

			$s = $this->state();
			$s['folderReceipts'] = array_filter($s['folderReceipts'] ?? [], fn ($r) => ($r['expires'] ?? 0) > time());
			if (count($s['folderReceipts']) >= 10) {
				throw new Problem('Too many unfinished folder creations. Wait for them to expire.', 429);
			}
			$s['folderReceipts'][$p['id']] = [
				'dispatchState' => 'ready',
				'receiptId' => $p['id'],
				'folderId' => $folder->getId(),
				'folderPath' => '/' . ltrim($parentMetadata['path'], '/'),
				'name' => $p['name'],
				'target' => $p['target'],
				'parentEtag' => $folder->getEtag(),
				'expires' => time() + 600,
				'identityScope' => $p['identityScope'],
				'identitySession' => $p['identitySession'],
			];
			$this->session->set(self::KEY, $s);

			return [
				'kind' => 'dav-create-folder',
				'receiptId' => $p['id'],
				'dav_path' => $base . rawurlencode($p['name']),
				'parent_resource_id' => 'nextcloud:files:' . $folder->getId(),
				'parent_path' => '/' . ltrim($parentMetadata['path'], '/'),
				'parent_etag' => $folder->getEtag(),
				'name' => $p['name'],
				'target' => $p['target'],
			];
		}

		return ['outcome' => 'not-dispatched', 'history' => 'not-integrated', 'proposalId' => $p['id'],
			'name' => $p['name'], 'parentResourceId' => $p['resourceId'], 'target' => $p['target'],
			'message' => 'Folder creation is unavailable in this version. No folder was created.'];
	}

	public function finishFolder(string $receiptId, string $createdFileId = ''): array {
		$this->scope->assertFolderCreateTool();
		if ($createdFileId === '' || strlen($createdFileId) > 128 || !ctype_alnum($createdFileId)) {
			throw new Problem('A valid native creation response ID is required.', 400);
		}
		$s = $this->state();
		$r = $s['folderReceipts'][$receiptId] ?? null;
		if (!$r || ($r['expires'] ?? 0) <= time()) {
			throw new Problem('Folder creation receipt expired or was already consumed.', 410);
		}
		$this->assertProposalIdentity($r);
		unset($s['folderReceipts'][$receiptId]);
		$this->session->set(self::KEY, $s);
		if (($r['dispatchState'] ?? '') !== 'executed' || ($r['executed'] ?? false) !== true
			|| !isset($r['createdNodeId'], $r['createdFileId']) || !hash_equals($r['createdFileId'], $createdFileId)) {
			throw new Problem('No matching native guarded creation was recorded. Inspect the destination.', 409);
		}

		$folder = $this->node($r['folderId']);
		if (!$folder instanceof Folder) {
			throw new Problem('The destination is no longer a folder.', 409);
		}
		$home = $this->root->getUserFolder($this->uid());
		$parentPath = '/' . ltrim($home->getRelativePath($folder->getPath()), '/');
		if ($parentPath !== $r['folderPath']) {
			throw new Problem('The destination folder moved. No success is claimed.', 409);
		}
		$this->scope->assertMovement($folder, $folder);
		if (!$folder->nodeExists($r['name'])) {
			throw new Problem('The created folder could not be confirmed. Inspect the destination before continuing.', 409);
		}
		$createdNode = $folder->get($r['name']);
		if (!$createdNode instanceof Folder) {
			throw new Problem('The created resource is not a directory.', 409);
		}
		if ($createdNode->getId() !== $r['createdNodeId'] || !hash_equals(\OCP\Files\DavUtil::getDavFileId($createdNode->getId()), $createdFileId)) {
			throw new Problem('The created folder identity does not match the creation response.', 409);
		}
		if (count($createdNode->getDirectoryListing()) !== 0) {
			throw new Problem('The created folder is not empty.', 409);
		}

		$createdMetadata = $this->metadata($createdNode, 'metadata');
		return [
			'outcome' => 'verified',
			'history' => 'audit-only',
			'actionId' => $r['journal']['id'],
			'resourceId' => 'nextcloud:files:' . $createdNode->getId(),
			'proposalId' => $r['receiptId'],
			'name' => $r['name'],
			'parentResourceId' => 'nextcloud:files:' . $folder->getId(),
			'parentPath' => $r['folderPath'],
			'target' => $r['target'],
			'folder' => $createdMetadata,
			'observedState' => [
				'id' => $createdNode->getId(),
				'name' => $createdNode->getName(),
				'path' => $r['target'],
				'etag' => $createdNode->getEtag(),
				'permissions' => $createdNode->getPermissions(),
				'is_directory' => true,
			],
		];
	}

	/** Called only inside an authenticated native DAV request, with its session reopened. */
	public function claimFolderDispatch(string $id): array {
		$s = $this->state();
		$r = $s['folderReceipts'][$id] ?? null;
		if (!$r || ($r['expires'] ?? 0) <= time() || ($r['dispatchState'] ?? '') !== 'ready') {
			throw new Problem('The folder ticket is expired, missing or already attempted.', 403);
		}
		$s['folderReceipts'][$id]['dispatchState'] = 'claimed';
		$this->session->set(self::KEY, $s);
		$this->assertProposalIdentity($r);
		$this->scope->assertFolderCreateTool();
		if (!$this->config->folderDispatchSupported()) {
			throw new Problem('Folder creation is unavailable for this locking configuration.', 403);
		}
		return $r;
	}

	public function completeFolderDispatch(string $id, int $createdId): void {
		$s = $this->state();
		$r = $s['folderReceipts'][$id] ?? null;
		if (!$r || ($r['dispatchState'] ?? '') !== 'claimed' || ($r['expires'] ?? 0) <= time()) {
			throw new Problem('The native creation ticket could not be completed.', 409);
		}
		$this->assertProposalIdentity($r);
		$created = $this->node($createdId);
		if (!$created instanceof Folder || !isset($r['journal'])) {
			throw new Problem('The folder audit could not be confirmed.', 409);
		}
		$this->journal->finish($this->journalIdentity(), $r['journal']['id'], $r['journal']['ticket'], 'verified',
			new VerifiedReadback($created->getEtag(), new JournalResource('files', 'parent:' . $r['folderId'] . '/name:' . $r['name'], 'folder:' . $createdId)));
		$s['folderReceipts'][$id]['dispatchState'] = 'executed';
		$s['folderReceipts'][$id]['executed'] = true;
		$s['folderReceipts'][$id]['createdNodeId'] = $createdId;
		$s['folderReceipts'][$id]['createdFileId'] = \OCP\Files\DavUtil::getDavFileId($createdId);
		$this->session->set(self::KEY, $s);
	}

	/** A rejected replay must not destroy the first request's verified receipt. */
	public function abandonFolderDispatch(string $id): void {
		$s = $this->state();
		if (($s['folderReceipts'][$id]['dispatchState'] ?? '') !== 'executed') {
			$journal = $s['folderReceipts'][$id]['journal'] ?? null;
			if ($journal) {
				try {
					$this->journal->finish($this->journalIdentity(), $journal['id'], $journal['ticket'], 'unknown');
				} catch (\Throwable) { /* Keep durable uncertain intent. */
				}
			}
			unset($s['folderReceipts'][$id]);
			$this->session->set(self::KEY, $s);
		}
	}

	/** Called after the ticket guard has rechecked the real locked native parent. */
	public function markFolderDispatched(string $id): void {
		$s = $this->state();
		$r = $s['folderReceipts'][$id] ?? null;
		if (!$r || $r['dispatchState'] !== 'claimed' || isset($r['journal'])) {
			throw new Problem('The folder attempt was consumed.', 410);
		}
		$parent = $this->node($r['folderId']);
		$grant = $this->scope->describeNode($parent, 'write');
		$journal = $this->journal->prepare($this->journalIdentity(), new JournalResource('files', 'parent:' . $r['folderId'] . '/name:' . $r['name'], 'folder:' . $r['folderId']),
			'nc_files_create_folder', ['operation' => 'create_folder', 'name' => $r['name'], 'sourceClass' => $grant['sourceClass']], [], ['parentId' => $r['folderId'], 'parentEtag' => $r['parentEtag']]);
		$s['folderReceipts'][$id]['journal'] = $journal;
		$this->session->set(self::KEY, $s);
		$this->journal->markDispatched($this->journalIdentity(), $journal['id'], $journal['ticket']);
	}
}
