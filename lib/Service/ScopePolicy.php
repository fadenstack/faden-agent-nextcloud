<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Service;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\SharedAi\Address;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IUserSession;
use OCP\Share\IManager;

/** Native policy only restricts the SDK's published contract; it never grants a central tool. */
class ScopePolicy {
	public const CONFIG_KEY = 'scope_policy';
	public const FILE_TOOLS = ['nc_get_file_metadata', 'nc_search_in_file', 'nc_search_content', 'nc_search_files',
		'nc_get_selected_file', 'nc_read_file', 'nc_list_folder', 'nc_create_text_file', 'nc_update_text_file'];
	public const HISTORY_TOOLS = ['nc_actions_undo', 'nc_actions_redo', 'nc_actions_reconcile', 'nc_actions_revalidate'];
	public const EXTENDED_READ_TOOLS = ['nc_files_organize_read', 'nc_files_shares_read'];
	public const FILE_MUTATION_TOOLS = ['nc_files_copy', 'nc_files_move', 'nc_files_share_readonly'];
	public const STRUCTURED_TOOLS = ['nc_tables_read', 'nc_tables_add_column', 'nc_tables_add_row', 'nc_tables_update_row', 'nc_tables_delete_row',
		'nc_deck_read', 'nc_deck_patch', 'nc_deck_create', 'nc_deck_move', 'nc_deck_assign', 'nc_deck_label'];
	public const COMMUNICATION_TOOLS = ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft', 'nc_talk_read', 'nc_talk_send_message'];
	public const WORKFLOW_TOOLS = ['nc_whiteboard_read', 'nc_whiteboard_create', 'nc_flow_read', 'nc_flow_create_draft', 'nc_flow_update_rule'];
	public const ENGINE_TOOLS = ['nc_windmill_read', 'nc_windmill_draft', 'nc_windmill_run', 'nc_n8n_read', 'nc_n8n_draft', 'nc_n8n_execute'];
	public const AGENTFILE_TOOLS = ['nc_agentfile_read'];
	public const CONTENT_TOOLS = ['nc_collectives_read', 'nc_collectives_create_page', 'nc_collectives_delete_page', 'nc_forms_read', 'nc_forms_create_form', 'nc_forms_submit_response', 'nc_notes_read', 'nc_notes_create', 'nc_bookmarks_read', 'nc_bookmarks_create'];
	public const DAV_TOOLS = ['nc_calendar_list', 'nc_calendar_read', 'nc_calendar_create', 'nc_calendar_patch', 'nc_calendar_delete',
		'nc_tasks_read', 'nc_tasks_create', 'nc_tasks_patch', 'nc_tasks_delete',
		'nc_contacts_list', 'nc_contacts_find', 'nc_contacts_read', 'nc_contacts_create', 'nc_contacts_patch', 'nc_contacts_delete'];
	private const LIMITS = ['calls' => 30, 'mutations' => 10, 'elapsedMs' => 180000, 'resultBytes' => 262144, 'records' => 200, 'bulkItems' => 20];
	private const CLASSES = ['standard', 'protected', 'unknown'];
	private const CLASSES_STRICTEST_FIRST = ['unknown', 'protected', 'standard'];
	private const AUDIENCES = ['private', 'shared', 'public', 'unknown'];

	/** The app a provider tool belongs to: its name is nc_<app>_<operation>. Null for Files and History tools. */
	public static function providerSection(string $tool): ?string {
		$all = [...self::DAV_TOOLS, ...self::STRUCTURED_TOOLS, ...self::COMMUNICATION_TOOLS, ...self::CONTENT_TOOLS,
			...self::WORKFLOW_TOOLS, ...self::ENGINE_TOOLS, ...self::AGENTFILE_TOOLS];
		return in_array($tool, $all, true) ? explode('_', $tool, 3)[1] : null;
	}

	/** Whether a provider tool may be offered for the active apps; Tasks also needs the calendar list. */
	public static function providerToolActive(string $tool, array $sections): bool {
		$section = self::providerSection($tool);
		return $section === null || in_array($section, $sections, true) || ($tool === 'nc_calendar_list' && in_array('tasks', $sections, true));
	}

	/** Provider tools of the apps the administrator turned on and this release (or the development option) allows. */
	private function activeProviderTools(): array {
		$sections = (new Configuration($this->config))->providerSections();
		return array_values(array_filter([...self::DAV_TOOLS, ...self::STRUCTURED_TOOLS, ...self::COMMUNICATION_TOOLS, ...self::CONTENT_TOOLS,
			...self::WORKFLOW_TOOLS, ...self::ENGINE_TOOLS, ...self::AGENTFILE_TOOLS], fn (string $tool): bool => self::providerToolActive($tool, $sections)));
	}

	/** @var ?array<int, list<Node>> the folders of the class rules while a check runs (withRuleFoldersOnce) */
	private ?array $ruleFolders = null;

	public function __construct(
		private IConfig $config,
		private IRootFolder $root,
		private IUserSession $users,
		private IManager $shares,
	) {
	}

	private function uid(): string {
		$user = $this->users->getUser();
		if ($user === null) {
			throw new Problem('Sign in to Nextcloud.', 401);
		}
		return $user->getUID();
	}

	/** Returns only public policy metadata; no credentials, share tokens or recipient lists. */
	public function getPolicy(string $uid, string $serverOrigin): array {
		if ($uid !== $this->uid()) {
			throw new Problem('The native account changed.', 401);
		}
		$development = $this->config->getAppValue(Application::APP_ID, 'development', '0') === '1';
		$shared = $this->shared();
		$configured = $shared ? $this->sharedOrigin($this->config->getAppValue(Application::APP_ID, Settings::URL_KEY, ''))
			: Configuration::origin($this->config->getAppValue(Application::APP_ID, 'server_url', ''), $development);
		$given = $shared ? $this->sharedOrigin($serverOrigin) : Configuration::origin($serverOrigin, $development);
		if ($this->config->getAppValue(Application::APP_ID, 'integration_enabled', '0') !== '1' || !hash_equals($configured, $given)) {
			throw new Problem('The configured integration is unavailable.', 403);
		}
		$settings = $this->settings();
		$policy = array_intersect_key($settings, array_flip(['sources', 'destinations', 'tools', 'sourceClasses', 'downstreamPolicy', 'destinationAudiences', 'movements', 'limits']));
		$stamp = [$uid, $configured, $this->config->getAppValue(Application::APP_ID, 'agent', ''),
			$this->config->getAppValue(Application::APP_ID, 'installed_version', ''), $settings, $development,
			$this->config->getAppValue(Application::APP_ID, 'files_bounded_content_enabled', '0')];
		if ($shared) {
			// Shared AI reads only (NC-D2): the contract's read tools and no destination, whatever the organisation's policy lists. A change of
			// address, model or server kind makes a new version, so an open panel starts again.
			$policy['tools'] = array_values(array_intersect($policy['tools'], Settings::READ_TOOLS));
			$policy['destinations'] = [];
			// Protected data needs a Fadenstack server set up for it. A "configured" downstream does not carry over to shared AI, so
			// every check refuses protected sources here (ASVS 5.0 V8.2.1).
			$policy['downstreamPolicy'] = 'unverified';
			$stamp[] = [Configuration::MODE_SHARED, $this->config->getAppValue(Application::APP_ID, Settings::URL_KEY, ''),
				$this->config->getAppValue(Application::APP_ID, Settings::MODEL_KEY, ''), $this->config->getAppValue(Application::APP_ID, Settings::KIND_KEY, '')];
		}
		return ['version' => hash('sha256', json_encode($stamp, JSON_THROW_ON_ERROR)), 'gatewayOrigin' => $configured,
			'aiMode' => $shared ? Configuration::MODE_SHARED : Configuration::MODE_SERVER,
			'developmentLoopback' => $development, 'boundedContentSearch' => !$shared && $development && $this->config->getAppValue(Application::APP_ID, 'files_bounded_content_enabled', '0') === '1',
			// No scope policy of the organisation's own: the product default, under which Mail and Talk open for Normal data.
			'defaultPolicy' => $this->isDefault(), ...$policy];
	}

	/** Whether the organisation configured no scope policy of its own, so the product default applies. */
	public function isDefault(): bool {
		return $this->config->getAppValue(Application::APP_ID, self::CONFIG_KEY, '') === '';
	}

	public function configStamp(): string {
		return $this->currentPolicy()['version'];
	}

	/** Server opt-in and native allowlist are mandatory even for direct HTTP requests. */
	public function assertFilesReadTool(string $name): void {
		if ($this->config->getAppValue(Application::APP_ID, 'files_reads_enabled', '0') !== '1'
			|| !in_array($name, self::EXTENDED_READ_TOOLS, true)
			|| !in_array($name, $this->currentPolicy()['tools'], true)) {
			throw new Problem('This Files read tool is unavailable under the current native policy.', 403);
		}
	}

	/** Server opt-in and development mode are mandatory for experimental folder creation. */
	public function assertFolderCreateTool(): void {
		if ($this->config->getAppValue(Application::APP_ID, 'development', '0') !== '1'
			|| $this->config->getAppValue(Application::APP_ID, 'folder_create_enabled', '0') !== '1'
			|| !in_array('nc_files_create_folder', $this->currentPolicy()['tools'], true)) {
			throw new Problem('Folder creation is unavailable under the current native policy.', 403);
		}
	}

	private function currentPolicy(): array {
		return $this->getPolicy($this->uid(), $this->config->getAppValue(Application::APP_ID, $this->shared() ? Settings::URL_KEY : 'server_url', ''));
	}

	private function shared(): bool {
		return $this->config->getAppValue(Application::APP_ID, Configuration::MODE_KEY, Configuration::MODE_SERVER) === Configuration::MODE_SHARED;
	}

	/** The shared AI service's origin, the destination of the panel's text with shared AI. */
	private function sharedOrigin(string $url): string {
		try {
			return Address::parse($url)->origin();
		} catch (Problem) {
			throw new Problem('The configured integration is unavailable.', 403);
		}
	}

	public function assertFileMutationTool(string $name): void {
		if ($this->config->getAppValue(Application::APP_ID, 'development', '0') !== '1'
			|| $this->config->getAppValue(Application::APP_ID, 'files_mutations_enabled', '0') !== '1'
			|| !in_array($name, self::FILE_MUTATION_TOOLS, true) || !in_array($name, $this->currentPolicy()['tools'], true)) {
			throw new Problem('This Files operation is outside the configured native tool scope.', 403);
		}
	}

	/** Sharing changes the audience even when the content is unchanged. */
	public function assertShareMovement(File $file): void {
		$policy = $this->currentPolicy();
		$grant = $this->describeNode($file, 'read');
		$this->describeNode($file, 'write');
		if (!in_array('shared', $policy['destinationAudiences'], true)
			|| !in_array(['source' => $grant['sourceClass'], 'destination' => 'shared'], $policy['movements'], true)) {
			throw new Problem('Sharing this content with another user is outside the configured movement policy.', 403);
		}
	}

	/** Empty configuration preserves the existing native-user Files integration, without downstream attestation. */
	private function settings(): array {
		$raw = $this->config->getAppValue(Application::APP_ID, self::CONFIG_KEY, '');
		if ($raw === '') {
			$tools = self::FILE_TOOLS;
			if ($this->config->getAppValue(Application::APP_ID, 'history_enabled', '0') === '1') {
				$tools = [...$tools, ...self::HISTORY_TOOLS];
			}
			if ($this->config->getAppValue(Application::APP_ID, 'files_reads_enabled', '0') === '1') {
				$tools = [...$tools, ...self::EXTENDED_READ_TOOLS];
			}
			if ($this->config->getAppValue(Application::APP_ID, 'development', '0') === '1'
				&& $this->config->getAppValue(Application::APP_ID, 'folder_create_enabled', '0') === '1') {
				$tools = [...$tools, 'nc_files_create_folder'];
			}
			// The apps turned on in the settings page work without a scope policy of their own.
			$tools = [...$tools, ...$this->activeProviderTools()];
			return ['revision' => 'legacy-files-v1', 'sources' => [['kind' => 'user-files']], 'destinations' => [['kind' => 'user-files']],
				'tools' => $tools, 'sourceClasses' => ['standard'], 'downstreamPolicy' => 'unverified',
				'destinationAudiences' => ['private'], 'movements' => [['source' => 'standard', 'destination' => 'private']],
				'classificationDefault' => 'standard', 'classificationRules' => [], 'limits' => self::LIMITS];
		}
		try {
			if (strlen($raw) > 32768) {
				throw new \InvalidArgumentException();
			}
			$value = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
			if (!is_array($value) || array_is_list($value)) {
				throw new \InvalidArgumentException();
			}
			$this->keys($value, ['revision', 'sources', 'destinations', 'tools', 'sourceClasses', 'downstreamPolicy', 'destinationAudiences', 'movements', 'classificationDefault', 'classificationRules', 'limits']);
			$sources = $this->scopes($value['sources'] ?? []);
			$destinations = $this->scopes($value['destinations'] ?? []);
			$tools = $this->enumList($value['tools'] ?? [], [...self::FILE_TOOLS, ...self::HISTORY_TOOLS, ...self::EXTENDED_READ_TOOLS, ...self::FILE_MUTATION_TOOLS, ...self::DAV_TOOLS, ...self::STRUCTURED_TOOLS, ...self::COMMUNICATION_TOOLS, ...self::CONTENT_TOOLS, ...self::WORKFLOW_TOOLS, ...self::ENGINE_TOOLS, ...self::AGENTFILE_TOOLS, 'nc_files_create_folder']);
			if (!$sources || !$tools || !is_string($value['revision'] ?? null) || strlen($value['revision']) < 1 || strlen($value['revision']) > 100) {
				throw new \InvalidArgumentException();
			}
			if ($this->config->getAppValue(Application::APP_ID, 'files_reads_enabled', '0') !== '1') {
				$tools = array_values(array_diff($tools, self::EXTENDED_READ_TOOLS));
			}
			if ($this->config->getAppValue(Application::APP_ID, 'development', '0') !== '1'
				|| $this->config->getAppValue(Application::APP_ID, 'files_mutations_enabled', '0') !== '1') {
				$tools = array_values(array_diff($tools, self::FILE_MUTATION_TOOLS));
			}
			// With the development option and the read switch, every provider tool stays, as before (the runtime policy
			// still refuses an app without its section). Otherwise only the released apps the settings page turned on.
			$developmentAll = $this->config->getAppValue(Application::APP_ID, 'development', '0') === '1'
				&& $this->config->getAppValue(Application::APP_ID, 'provider_reads_enabled', '0') === '1';
			$active = $developmentAll ? [] : $this->activeProviderTools();
			$tools = array_values(array_filter($tools, fn (string $tool): bool => self::providerSection($tool) === null || $developmentAll || in_array($tool, $active, true)));
			if ($this->config->getAppValue(Application::APP_ID, 'development', '0') !== '1'
				|| $this->config->getAppValue(Application::APP_ID, 'folder_create_enabled', '0') !== '1') {
				$tools = array_values(array_diff($tools, ['nc_files_create_folder']));
			}
			$classes = $this->enumList($value['sourceClasses'] ?? ['standard'], self::CLASSES);
			$audiences = $this->enumList($value['destinationAudiences'] ?? ['private'], self::AUDIENCES);
			$downstream = $value['downstreamPolicy'] ?? 'unverified';
			$default = $value['classificationDefault'] ?? 'unknown';
			if (!in_array($downstream, ['unverified', 'configured'], true) || !in_array($default, self::CLASSES, true) || !$classes) {
				throw new \InvalidArgumentException();
			}
			$movements = $value['movements'] ?? [];
			$rules = $value['classificationRules'] ?? [];
			if (!is_array($movements) || !array_is_list($movements) || count($movements) > 12 || !is_array($rules) || !array_is_list($rules) || count($rules) > 32) {
				throw new \InvalidArgumentException();
			}
			foreach ($movements as &$rule) {
				if (!is_array($rule)) {
					throw new \InvalidArgumentException();
				}
				$this->keys($rule, ['source', 'destination']);
				if (!in_array($rule['source'] ?? null, self::CLASSES, true) || !in_array($rule['destination'] ?? null, self::AUDIENCES, true)) {
					throw new \InvalidArgumentException();
				}
				$rule = ['source' => $rule['source'], 'destination' => $rule['destination']];
			}
			unset($rule);
			foreach ($rules as &$rule) {
				if (!is_array($rule) || !in_array($rule['class'] ?? null, self::CLASSES, true)) {
					throw new \InvalidArgumentException();
				}
				$this->keys($rule, ['scope', 'class']);
				$rule['scope'] = $this->scopes([$rule['scope'] ?? null])[0];
			}
			unset($rule);
			$limits = $value['limits'] ?? [];
			if (!is_array($limits)) {
				throw new \InvalidArgumentException();
			}
			$this->keys($limits, array_keys(self::LIMITS));
			$limits = [...self::LIMITS, ...$limits];
			foreach ($limits as $key => $limit) {
				if (!is_int($limit) || $limit < 1 || $limit > self::LIMITS[$key]) {
					throw new \InvalidArgumentException();
				}
			}
			return ['revision' => $value['revision'], 'sources' => $sources, 'destinations' => $destinations, 'tools' => $tools,
				'sourceClasses' => $classes, 'downstreamPolicy' => $downstream, 'destinationAudiences' => $audiences,
				'movements' => $movements, 'classificationDefault' => $default, 'classificationRules' => $rules, 'limits' => $limits];
		} catch (\Throwable $e) {
			throw new Problem('The administrator scope policy is invalid. No agent operation is available.', 503);
		}
	}

	private function keys(array $value, array $allowed): void {
		if (array_diff(array_keys($value), $allowed)) {
			throw new \InvalidArgumentException();
		}
	}

	private function enumList(mixed $value, array $allowed): array {
		if (!is_array($value) || !array_is_list($value) || count($value) !== count(array_unique($value, SORT_REGULAR)) || array_diff($value, $allowed)) {
			throw new \InvalidArgumentException();
		}
		return $value;
	}

	private function scopes(mixed $scopes): array {
		if (!is_array($scopes) || !array_is_list($scopes) || count($scopes) > 8) {
			throw new \InvalidArgumentException();
		}
		$normalized = [];
		foreach ($scopes as $scope) {
			if (!is_array($scope)) {
				throw new \InvalidArgumentException();
			}
			if (($scope['kind'] ?? null) === 'user-files') {
				$this->keys($scope, ['kind']);
				$normalized[] = ['kind' => 'user-files'];
			} else {
				$this->keys($scope, ['kind', 'resourceId']);
				if (!in_array($scope['kind'] ?? null, ['file', 'folder'], true)) {
					throw new \InvalidArgumentException();
				}
				$this->id($scope['resourceId'] ?? '');
				$normalized[] = ['kind' => $scope['kind'], 'resourceId' => $scope['resourceId']];
			}
		}
		if (count(array_unique(array_map(fn ($scope) => json_encode($scope, JSON_THROW_ON_ERROR), $normalized))) !== count($normalized)) {
			throw new \InvalidArgumentException();
		}
		return $normalized;
	}

	private function id(string $reference): int {
		if (!preg_match('/^nextcloud:files:([1-9][0-9]{0,14})$/D', $reference, $match)) {
			throw new Problem('Use a canonical Nextcloud file reference.', 400);
		}
		return (int)$match[1];
	}

	private function nodes(int $id): array {
		return $this->root->getUserFolder($this->uid())->getById($id);
	}

	private function within(Node $node, Node $folder): bool {
		return $node->getPath() === $folder->getPath() || str_starts_with($node->getPath(), rtrim($folder->getPath(), '/') . '/');
	}

	private function matches(Node $node, array $scope): bool {
		if ($scope['kind'] === 'user-files') {
			return $this->within($node, $this->root->getUserFolder($this->uid()));
		}
		$id = $this->id($scope['resourceId']);
		if ($scope['kind'] === 'file') {
			return $node instanceof File && $node->getId() === $id;
		}
		foreach ($this->ruleFolders($id) as $folder) {
			if ($folder instanceof Folder && $folder->isReadable() && $this->within($node, $folder)) {
				return true;
			}
		}
		return false;
	}

	public function resolve(string $reference, string $purpose = 'metadata'): array {
		$id = $this->id($reference);
		$nodes = $this->nodes($id);
		foreach ($nodes as $node) {
			try {
				return $this->describeNode($node, $purpose);
			} catch (Problem $e) {
				if (!in_array($e->status, [403, 404], true)) {
					throw $e;
				}
			}
		}
		if ($nodes === [] && $this->inOwnTrash($id)) {
			throw new Problem('The file was deleted.', 410);
		}
		throw new Problem('The source is unavailable in the configured agent scope.', 404);
	}

	/**
	 * A file the person deleted lies in their own trash and is gone for everyone until they restore it. Only their own
	 * trash is looked at: whether a file of someone else exists stays unsaid, so everything else is refused as before.
	 */
	private function inOwnTrash(int $id): bool {
		try {
			$trash = $this->root->get('/' . $this->uid() . '/files_trashbin/files');
		} catch (NotFoundException) {
			return false;
		}
		return $trash instanceof Folder && $trash->getById($id) !== [];
	}

	public function describeNode(Node $node, string $purpose = 'metadata', bool $probe = true): array {
		if (!in_array($purpose, ['metadata', 'read', 'write', 'history'], true)) {
			throw new Problem('Invalid native resource purpose.');
		}
		$policy = $this->currentPolicy();
		if (!$node->isReadable() || !$this->within($node, $this->root->getUserFolder($this->uid()))) {
			throw new Problem('The source is unavailable in the configured agent scope.', 404);
		}
		if ($purpose === 'write' && (($node instanceof Folder && !$node->isCreatable()) || ($node instanceof File && !$node->isUpdateable()))) {
			throw new Problem('The destination is not writable.', 403);
		}
		$scope = null;
		foreach ($policy[$purpose === 'write' ? 'destinations' : 'sources'] as $candidate) {
			if ($this->matches($node, $candidate)) {
				$scope = $candidate;
				break;
			}
		}
		if ($scope === null) {
			throw new Problem('The source is unavailable in the configured agent scope.', 404);
		}
		if ($probe && in_array($purpose, ['read', 'history'], true) && $node instanceof File) {
			// The probe opens the contents. Nextcloud's PHP file API opens a file from a share with download turned
			// off as it opens any other (only its DAV and download paths refuse), so ask the share itself first.
			if (!ShareDownload::allowed($node, $this->root->getUserFolder($this->uid())->getPath())) {
				throw new Problem(ShareDownload::MESSAGE, 403);
			}
			$stream = $node->fopen('rb');
			if (!is_resource($stream)) {
				throw new Problem('The source is unavailable in the configured agent scope.', 403);
			}
			fclose($stream);
		}
		$class = $this->classification($node);
		if (in_array($purpose, ['read', 'history'], true) && ($class === 'unknown' || !in_array($class, $policy['sourceClasses'], true)
			|| ($class === 'protected' && $policy['downstreamPolicy'] !== 'configured'))) {
			throw new Problem('This source is not allowed for the configured agent processing policy.', 403);
		}
		return ['resourceId' => 'nextcloud:files:' . $node->getId(), 'revision' => $node->getEtag(),
			'sourceClass' => $class, 'audience' => $this->audience($node), 'scope' => $scope];
	}

	/**
	 * The class of a file another app reads through its ID, such as a note. It is refused where a read in Files would be
	 * refused: an unknown class, a class the policy does not allow, or a protected one without a configured downstream.
	 */
	public function readClass(Node $node): string {
		return $this->readClassOfPlaces([$node]);
	}

	/**
	 * The read class of one file in all its places (getById gives each): the strictest class of them counts, and the file
	 * is refused (403) where readClass() refuses it. No place at all: refused, as no class can be checked.
	 *
	 * @param list<Node> $places
	 */
	public function readClassOfPlaces(array $places): string {
		if ($places === []) {
			throw new Problem('This source is not allowed for the configured agent processing policy.', 403);
		}
		$policy = $this->currentPolicy();
		$found = array_map(fn (Node $node): string => $this->classification($node), $places);
		$class = array_values(array_filter(self::CLASSES_STRICTEST_FIRST, static fn (string $each): bool => in_array($each, $found, true)))[0] ?? 'unknown';
		if ($class === 'unknown' || !in_array($class, $policy['sourceClasses'], true) || ($class === 'protected' && $policy['downstreamPolicy'] !== 'configured')) {
			throw new Problem('This source is not allowed for the configured agent processing policy.', 403);
		}
		return $class;
	}

	/**
	 * Runs `$check` with the folders of the class rules resolved once, for the many files of one answer. Inside a check
	 * that runs already, it adds nothing.
	 *
	 * @template T
	 * @param callable(): T $check
	 * @return T
	 */
	public function withRuleFoldersOnce(callable $check): mixed {
		if ($this->ruleFolders !== null) {
			return $check();
		}
		$this->ruleFolders = [];
		try {
			return $check();
		} finally {
			$this->ruleFolders = null;
		}
	}

	/** A rule's folder by its ID: once per check within withRuleFoldersOnce(), else looked up each time. */
	private function ruleFolders(int $id): array {
		if ($this->ruleFolders === null) {
			return $this->nodes($id);
		}
		return $this->ruleFolders[$id] ??= $this->nodes($id);
	}

	/** Disable the read probe only while holding an already-authorized native write stream. */
	public function assertMovement(Node $source, Node $destination, bool $probe = true): void {
		$policy = $this->currentPolicy();
		$from = $this->describeNode($source, 'read', $probe);
		$to = $this->describeNode($destination, 'write');
		if ($to['audience'] === 'unknown' || !in_array($to['audience'], $policy['destinationAudiences'], true)
			|| !in_array(['source' => $from['sourceClass'], 'destination' => $to['audience']], $policy['movements'], true)) {
			throw new Problem('This content cannot be saved to the destination audience under the configured agent policy.', 403);
		}
	}

	private function classification(Node $node): string {
		$settings = $this->settings();
		$matched = [];
		foreach ($settings['classificationRules'] as $rule) {
			// A configured protected folder that cannot be resolved must not silently downgrade a shared child.
			if ($rule['scope']['kind'] === 'folder' && !$this->ruleFolders($this->id($rule['scope']['resourceId']))) {
				return 'unknown';
			}
			if ($this->matches($node, $rule['scope'])) {
				$matched[] = $rule['class'];
			}
		}
		foreach (self::CLASSES_STRICTEST_FIRST as $class) {
			if (in_array($class, $matched, true)) {
				return $class;
			}
		}
		return $settings['classificationDefault'];
	}

	/** Public IManager access list includes inherited parent sharing. Never expose its recipients/tokens. */
	public function audience(Node $node): string {
		try {
			$list = $this->shares->getAccessList($node, true, false);
			$users = $list['users'] ?? [];
			$mail = $list['mail'] ?? [];
			$public = $list['public'] ?? false;
			$remote = $list['remote'] ?? false;
			if (!is_array($users) || !is_array($mail) || !is_bool($public) || !is_bool($remote)
				|| array_filter([...$users, ...$mail], fn ($value) => !is_string($value))) {
				return 'unknown';
			}
			if ($public) {
				return 'public';
			}
			if ($remote || $mail || array_diff($users, [$this->uid()])) {
				return 'shared';
			}
			return $node->getOwner()?->getUID() === $this->uid() ? 'private' : 'unknown';
		} catch (\Throwable $e) {
			return 'unknown';
		}
	}

	/** Narrow before DAV/native indexed discovery; never query a broader scope then filter its counts. */
	public function searchScope(string $requested = 'all'): string {
		$scopes = $this->currentPolicy()['sources'];
		foreach ($scopes as $scope) {
			if ($scope['kind'] === 'user-files') {
				if ($requested !== 'all') {
					$this->resolve($requested);
				}
				return $requested;
			}
		}
		if ($requested === 'all' && count($scopes) === 1 && $scopes[0]['kind'] === 'folder') {
			return $scopes[0]['resourceId'];
		}
		foreach ($scopes as $scope) {
			if ($scope['kind'] === 'folder' && $requested === $scope['resourceId']) {
				$this->resolve($requested);
				return $requested;
			}
		}
		throw new Problem('Choose a configured source folder before searching.', 403);
	}

	public function indexedContentAllowed(): bool {
		return in_array(['kind' => 'user-files'], $this->currentPolicy()['sources'], true) && $this->everyClassAllowed();
	}

	/**
	 * Whether every file has a class the agent may read: no class rules, and a default class the policy allows. Then
	 * readClass() refuses no file for its class, so a list of another app's items need not look up each file.
	 */
	public function everyClassAllowed(): bool {
		$policy = $this->currentPolicy();
		$settings = $this->settings();
		$class = $settings['classificationDefault'];
		return !$settings['classificationRules'] && $class !== 'unknown' && in_array($class, $policy['sourceClasses'], true)
			&& ($class !== 'protected' || $policy['downstreamPolicy'] === 'configured');
	}
}
