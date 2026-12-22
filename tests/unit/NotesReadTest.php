<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\ContentAuthority;
use OCA\FadenstackAgent\Providers\ContentPlan;
use OCA\FadenstackAgent\Providers\NativeApiBridge;
use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IAttributes;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading Notes: the list carries names and details, never text; a note's text comes only by its ID, through the file
 * with the same ID, with the download check, the class and the size limit of Files. Input: the answers recorded from
 * each tested Notes version.
 */
final class NotesReadTest extends TestCase {
	private const HOME = '/alice/files';
	private const FIELDS = ['id', 'title', 'category', 'changed', 'favourite'];

	/** @var list<string> the paths the app was asked for */
	private array $asked = [];
	/** @var array<int, File|Folder|list<File>> the files by ID; a list: one file in several places */
	private array $files = [];
	private string $classDefault = 'standard';
	/** The class rules of the policy, such as a protected folder. */
	private array $classRules = [];
	/** The classes the configured processing allows. */
	private array $sourceClasses = ['standard'];
	/** How often a file was looked up by its ID. */
	private int $lookups = 0;
	/** @var list<int> the IDs looked up, in order */
	private array $lookedUp = [];

	public static function versions(): array {
		return ['5.0.2' => ['5.0.2'], '6.1.0' => ['6.1.0'], '6.1.2' => ['6.1.2']];
	}

	private static function recorded(string $version, string $name): mixed {
		$path = __DIR__ . '/../fixtures/native-apps/notes/' . $version . '/' . $name . '.json';
		return json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR)['body'];
	}

	/** The recorded list, with `$count` entries of the same shape when given. */
	private static function list(string $version, ?int $count = null): array {
		$list = self::recorded($version, 'list-without-text');
		if ($count === null) {
			return $list;
		}
		return $count === 0 ? [] : array_map(static fn (int $i): array => ['id' => 1000 + $i, 'title' => 'Note ' . $i, 'modified' => 1797800000 + $i] + $list[0], range(1, $count));
	}

	private function storage(?bool $download = null): IStorage {
		if ($download === null) {
			$storage = $this->createMock(IStorage::class);
			$storage->method('getId')->willReturn('home::alice');
			$storage->method('instanceOfStorage')->willReturn(false);
			return $storage;
		}
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('getId')->willReturn('shared::bob');
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class) => $class === ISharedStorage::class);
		$attributes = $this->createMock(IAttributes::class);
		$attributes->method('getAttribute')->willReturnCallback(static fn (string $scope, string $key) => $scope === 'permissions' && $key === 'download' ? $download : null);
		$share = $this->createMock(IShare::class);
		$share->method('getAttributes')->willReturn($attributes);
		$storage->method('getShare')->willReturn($share);
		return $storage;
	}

	/**
	 * The file of a note in the person's Notes folder; `$download` false: in a share with download turned off. `$folder`:
	 * the folder below Notes it is in.
	 */
	private function file(int $id, string $text, ?bool $download = null, ?int $size = null, string $folder = ''): File {
		$home = $this->createMock(Folder::class);
		$home->method('getPath')->willReturn(self::HOME);
		$home->method('getStorage')->willReturn($this->storage());
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getPath')->willReturn(self::HOME . '/Notes/' . ($folder === '' ? '' : $folder . '/') . 'Note ' . $id . '.md');
		$file->method('getStorage')->willReturn($this->storage($download));
		$file->method('getParent')->willReturn($home);
		$file->method('isReadable')->willReturn(true);
		$file->method('getSize')->willReturn($size ?? strlen($text));
		$file->method('getContent')->willReturn($text);
		$file->method('getEtag')->willReturn('etag-' . $id);
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$file->method('getOwner')->willReturn($owner);
		return $file;
	}

	private function plan(string $version, array $list): ContentPlan {
		$scope = ['revision' => 'notes-read', 'sources' => [['kind' => 'user-files']], 'destinations' => [],
			'tools' => ScopePolicy::CONTENT_TOOLS, 'sourceClasses' => $this->sourceClasses,
			'downstreamPolicy' => in_array('protected', $this->sourceClasses, true) ? 'configured' : 'unverified',
			'destinationAudiences' => [], 'movements' => [], 'classificationDefault' => $this->classDefault, 'classificationRules' => $this->classRules];
		$policy = ['version' => 1, 'notes' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['personal'], 'sourceClass' => 'standard']];
		$settings = ['integration_enabled' => '1', 'development' => '1', 'provider_reads_enabled' => '1', 'server_url' => 'https://cloud.test', 'agent' => 'test',
			'provider_policy' => json_encode($policy), 'scope_policy' => json_encode($scope)];
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getSystemValueString')->willReturnCallback(static fn ($key, $default = '') => $key === 'overwrite.cli.url' ? 'https://cloud.test' : $default);
		$config->method('getSystemValueBool')->willReturnCallback(static fn ($key, $default = false) => $default);
		$config->method('getSystemValue')->willReturnCallback(static fn ($key, $default = '') => $default);
		$users = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users->method('getUser')->willReturn($user);
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('current-native-session');
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($key) => $key === 'Cookie' ? 'session=synthetic-only' : 'synthetic-csrf');
		$clients = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$clients->method('newClient')->willReturn($client);
		$answers = ['/apps/notes/api/v1/settings' => self::recorded($version, 'settings'), '/apps/notes/api/v1/notes?exclude=content' => $list];
		$client->method('request')->willReturnCallback(function ($method, $url) use ($answers) {
			// An app's route comes through index.php (NativeApiBridge::entry).
			$path = preg_replace('~^/index\.php(?=/apps/)~', '', substr($url, strlen('https://cloud.test')));
			$this->asked[] = $path;
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(isset($answers[$path]) ? 200 : 404);
			$response->method('getBody')->willReturn(json_encode($answers[$path] ?? ['message' => 'Not found']));
			$response->method('getHeader')->willReturn('');
			return $response;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturnCallback(static fn ($app) => $app === 'notes' ? $version : '');
		$notesFolder = $this->createMock(Folder::class);
		$notesFolder->method('isReadable')->willReturn(true);
		$notesFolder->method('isCreatable')->willReturn(true);
		$notesFolder->method('getId')->willReturn(9);
		$home = $this->createMock(Folder::class);
		$home->method('getPath')->willReturn(self::HOME);
		$home->method('isReadable')->willReturn(true);
		$home->method('nodeExists')->willReturn(true);
		$home->method('get')->willReturn($notesFolder);
		$home->method('getById')->willReturnCallback(function (int $id) {
			$this->lookups++;
			$this->lookedUp[] = $id;
			return isset($this->files[$id]) ? (is_array($this->files[$id]) ? $this->files[$id] : [$this->files[$id]]) : [];
		});
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($home);
		$shares = $this->createMock(IManager::class);
		$shares->method('getAccessList')->willReturn(['users' => ['alice'], 'mail' => [], 'public' => false, 'remote' => false]);
		$configuration = new Configuration($config);
		$files = new ScopePolicy($config, $root, $users, $shares);
		$policies = new ProviderPolicy($config, $configuration, $files, $users);
		return new ContentPlan(new ContentAuthority(new NativeApiBridge($config, $clients, $request, $session, $users), $policies, $apps, $users, $config,
			$this->createMock(IAppConfig::class), $this->createMock(IGroupManager::class), $root, $files), $configuration);
	}

	/** The list holds the named fields only: no text, no path, no version tag; it asks the app without the text. */
	#[DataProvider('versions')]
	public function testTheListNamesTheNotesWithoutTheirText(string $version): void {
		$list = self::list($version);
		$answer = $this->plan($version, $list)->read('notes', []);
		self::assertSame(['/apps/notes/api/v1/settings', '/apps/notes/api/v1/notes?exclude=content'], array_values(array_unique($this->asked)));
		self::assertCount(count($list), $answer['notes']);
		foreach ($answer['notes'] as $note) {
			self::assertSame(self::FIELDS, array_keys($note));
		}
		$first = array_values(array_filter($answer['notes'], static fn (array $note) => $note['id'] === $list[0]['id']))[0];
		self::assertSame(['id' => $list[0]['id'], 'title' => $list[0]['title'], 'category' => $list[0]['category'],
			'changed' => gmdate('Y-m-d\TH:i:s\Z', $list[0]['modified']), 'favourite' => $list[0]['favorite']], $first);
		self::assertTrue($answer['complete']);
		self::assertSame(0, $answer['withheld']);
		self::assertNull($answer['note']);
		$json = json_encode($answer, JSON_THROW_ON_ERROR);
		foreach (['internalPath', 'etag', 'content', 'destination', '/Notes/'] as $never) {
			self::assertStringNotContainsString($never, $json);
		}
	}

	public static function counts(): array {
		return ['none' => [0, 0, true], 'the limit' => [50, 50, true], 'one more' => [51, 50, false], 'many' => [300, 50, false], 'very many' => [3000, 50, false]];
	}

	/** A long list is answered in part: the 50 changed last, and a note on how to narrow it. */
	#[DataProvider('counts')]
	public function testTheNotesChangedLastAreAnsweredInPart(int $count, int $shown, bool $complete): void {
		$answer = $this->plan('6.1.2', self::list('6.1.2', $count))->read('notes', []);
		self::assertCount($shown, $answer['notes']);
		self::assertSame($complete, $answer['complete']);
		if ($count > 0) {
			self::assertSame('Note ' . $count, $answer['notes'][0]['title']);
		}
		self::assertSame($complete ? null : 'More notes match than the 50 shown, which are the ones changed last. Search the titles with query, or choose a category.', $answer['note']);
	}

	/** `category` filters, `query` searches the titles; neither looks at the text. */
	public function testACategoryAndASearchOfTitlesNarrowTheList(): void {
		$list = [['id' => 1, 'title' => 'Budget plan', 'category' => 'Work', 'modified' => 1797800001] + self::list('6.1.2')[0],
			['id' => 2, 'title' => 'Holiday', 'category' => 'Work', 'modified' => 1797800002] + self::list('6.1.2')[0],
			['id' => 3, 'title' => 'budget at home', 'category' => '', 'modified' => 1797800003] + self::list('6.1.2')[0]];
		self::assertSame([2, 1], array_column($this->plan('6.1.2', $list)->read('notes', ['category' => 'Work'])['notes'], 'id'));
		self::assertSame([3, 1], array_column($this->plan('6.1.2', $list)->read('notes', ['query' => 'BUDGET'])['notes'], 'id'));
		self::assertSame([1], array_column($this->plan('6.1.2', $list)->read('notes', ['query' => 'budget', 'category' => 'Work'])['notes'], 'id'));
	}

	/** A note's text comes through the file with the note's ID, never from the Notes app. */
	#[DataProvider('versions')]
	public function testANoteIsReadThroughItsFile(string $version): void {
		$list = self::list($version);
		$id = $list[0]['id'];
		$this->files[$id] = $this->file($id, "# Plan\n\nKick-off on Monday.");
		$answer = $this->plan($version, $list)->read('notes', ['noteId' => $id]);
		self::assertSame(['id', 'title', 'category', 'changed', 'favourite', 'text', 'part', 'parts', 'complete', 'withheld', 'note'], array_keys(array_diff_key($answer, ['resource' => true])));
		self::assertSame("# Plan\n\nKick-off on Monday.", $answer['text']);
		self::assertSame([1, 1, true, null], [$answer['part'], $answer['parts'], $answer['complete'], $answer['note']]);
		self::assertSame($list[0]['title'], $answer['title']);
		self::assertNotContains('/apps/notes/api/v1/notes/' . $id, $this->asked);
		self::assertSame('private', $answer['resource']['audience']);
		self::assertSame('standard', $answer['resource']['sourceClass']);
	}

	/** Only a note of the person's own list is read: another ID is refused before any file is looked at. */
	public function testANoteThatIsNotInTheListIsRefused(): void {
		$this->files[999] = $this->file(999, 'SOMEONE-ELSE');
		try {
			$this->plan('6.1.2', self::list('6.1.2'))->read('notes', ['noteId' => 999]);
			self::fail('A note outside the list was read.');
		} catch (Problem $problem) {
			self::assertSame(404, $problem->status);
		}
	}

	public static function nameOnly(): array {
		return [
			'download turned off' => [false, null, 'This note is in a share with download turned off, so the agent sees its name and details, not its text.'],
			'no file for the ID' => [null, null, 'The text of this note could not be read, so only its name and details are shown.'],
			'larger than Files reads' => [true, 2097153, 'This note is larger than the agent reads, so only its name and details are shown.'],
		];
	}

	/** Download turned off, no file or a file too large: the name and details, not the text. It fails closed. */
	#[DataProvider('nameOnly')]
	public function testWithoutTheTextTheNameAndDetailsAreShown(?bool $download, ?int $size, string $note): void {
		$list = self::list('6.1.2');
		$id = $list[0]['id'];
		if ($download !== null) {
			$this->files[$id] = $this->file($id, 'SECRET-TEXT', $download ? null : false, $size);
		}
		$answer = $this->plan('6.1.2', $list)->read('notes', ['noteId' => $id]);
		self::assertNull($answer['text']);
		self::assertFalse($answer['complete']);
		self::assertSame($note, $answer['note']);
		self::assertSame($list[0]['title'], $answer['title']);
		self::assertStringNotContainsString('SECRET-TEXT', json_encode($answer, JSON_THROW_ON_ERROR));
	}

	/** A text that is not plain text is not passed on. */
	public function testATextThatIsNotPlainTextIsNotShown(): void {
		$list = self::list('6.1.2');
		$this->files[$list[0]['id']] = $this->file($list[0]['id'], "binary\0\xff");
		$answer = $this->plan('6.1.2', $list)->read('notes', ['noteId' => $list[0]['id']]);
		self::assertNull($answer['text']);
		self::assertSame('The text of this note is not plain text, so only its name and details are shown.', $answer['note']);
	}

	/** A long text comes in parts of 50,000 characters, and the answer says which part it is. Nothing is cut silently. */
	public function testALongTextComesInParts(): void {
		$list = self::list('6.1.2');
		$id = $list[0]['id'];
		$text = str_repeat('a', 50000) . str_repeat('ü', 50000) . str_repeat('c', 20000);
		$this->files[$id] = $this->file($id, $text);
		$first = $this->plan('6.1.2', $list)->read('notes', ['noteId' => $id]);
		self::assertSame(str_repeat('a', 50000), $first['text']);
		self::assertSame([1, 3, false], [$first['part'], $first['parts'], $first['complete']]);
		self::assertSame('This is part 1 of 3 of the note\'s text. Ask with part 2 for the next.', $first['note']);
		$second = $this->plan('6.1.2', $list)->read('notes', ['noteId' => $id, 'part' => 2]);
		self::assertSame(str_repeat('ü', 50000), $second['text']);
		$last = $this->plan('6.1.2', $list)->read('notes', ['noteId' => $id, 'part' => 3]);
		self::assertSame([str_repeat('c', 20000), 'This is part 3 of 3 of the note\'s text.'], [$last['text'], $last['note']]);
		self::assertSame(400, $this->refused(fn () => $this->plan('6.1.2', $list)->read('notes', ['noteId' => $id, 'part' => 4])));
	}

	/** The file's class in Files counts: a note in a protected place is protected, and refused where Files would refuse it. */
	public function testTheClassOfTheFileCounts(): void {
		$this->classDefault = 'protected';
		$list = self::list('6.1.2');
		$this->files[$list[0]['id']] = $this->file($list[0]['id'], 'PROTECTED-TEXT');
		try {
			$this->plan('6.1.2', $list)->read('notes', ['noteId' => $list[0]['id']]);
			self::fail('A protected note was read under a policy that does not allow it.');
		} catch (Problem $problem) {
			self::assertSame(403, $problem->status);
		}
	}

	/**
	 * A protected folder in the Notes folder: Secret (77). Note 1 is in it, notes 2 and 3 are not. The policy does not
	 * let the agent read protected files.
	 */
	private function protectedFolder(): array {
		$secret = $this->createMock(Folder::class);
		$secret->method('getPath')->willReturn(self::HOME . '/Notes/Secret');
		$secret->method('isReadable')->willReturn(true);
		$this->files[77] = $secret;
		$this->classRules = [['scope' => ['kind' => 'folder', 'resourceId' => 'nextcloud:files:77'], 'class' => 'protected']];
		$this->files[1] = $this->file(1, 'SECRET-TEXT', folder: 'Secret');
		$this->files[2] = $this->file(2, 'Holiday text');
		$this->files[3] = $this->file(3, 'Home budget text');
		return [['id' => 1, 'title' => 'Budget plan', 'category' => 'Work', 'modified' => 1797800001] + self::list('6.1.2')[0],
			['id' => 2, 'title' => 'Holiday', 'category' => 'Work', 'modified' => 1797800002] + self::list('6.1.2')[0],
			['id' => 3, 'title' => 'budget at home', 'category' => '', 'modified' => 1797800003] + self::list('6.1.2')[0]];
	}

	/**
	 * A note whose file the agent may not read by its class is left out of the list, as Files leaves such a file out of a
	 * folder list, and counted as withheld. Its title does not reach the AI. ASVS 5.0 V8.2.2.
	 */
	public function testANoteInAFolderTheAgentMayNotReadIsLeftOutAndCounted(): void {
		$list = $this->protectedFolder();
		$answer = $this->plan('6.1.2', $list)->read('notes', []);
		self::assertSame([3, 2], array_column($answer['notes'], 'id'));
		self::assertSame(1, $answer['withheld']);
		self::assertSame('1 entry is not shown, because the configured policy does not let the assistant read it.', $answer['note']);
		self::assertTrue($answer['complete']);
		self::assertStringNotContainsString('Budget plan', json_encode($answer, JSON_THROW_ON_ERROR));
	}

	/**
	 * Under class rules a search or a category gives no count, and always the same note, with or without a hit: a count
	 * would tell, search by search, which titles the agent may not read.
	 */
	public function testUnderClassRulesASearchOrACategoryGivesNoCount(): void {
		$list = $this->protectedFolder();
		foreach ([[['query' => 'budget'], [3]], [['category' => 'Work'], [2]], [['query' => 'Holiday'], [2]], [['query' => 'Budget p'], [3]]] as [$args, $ids]) {
			$answer = $this->plan('6.1.2', $list)->read('notes', $args);
			self::assertSame($ids, array_column($answer['notes'], 'id'), json_encode($args));
			self::assertSame(0, $answer['withheld'], json_encode($args));
			self::assertSame('Entries the agent may not read are not shown.', $answer['note'], json_encode($args));
			self::assertTrue($answer['complete']);
			self::assertStringNotContainsString('Budget plan', json_encode($answer, JSON_THROW_ON_ERROR));
		}
		// Without class rules, a search says nothing of the kind.
		$this->classRules = [];
		self::assertNull($this->plan('6.1.2', $list)->read('notes', ['query' => 'budget'])['note']);
	}

	/**
	 * A search that no note the agent may read fits gives the notes changed last instead, with a note, and is not
	 * complete. A match the agent may not read changes nothing: "plan" fits only the protected note, and gets exactly the
	 * answer of a search that fits nothing.
	 */
	public function testASearchThatFitsNothingReadableGivesTheNotesChangedLast(): void {
		$list = $this->protectedFolder();
		$hidden = $this->plan('6.1.2', $list)->read('notes', ['query' => 'plan']);
		$none = $this->plan('6.1.2', $list)->read('notes', ['query' => 'nothing']);
		unset($hidden['resource'], $none['resource']);
		self::assertSame($none, $hidden);
		self::assertSame([3, 2], array_column($none['notes'], 'id'));
		self::assertSame([false, 0, 'No note title fits these words. These are the notes changed last; choose one by its title. Entries the agent may not read are not shown.'], [$none['complete'], $none['withheld'], $none['note']]);
		self::assertStringNotContainsString('Budget plan', json_encode($hidden, JSON_THROW_ON_ERROR));
		// The category stays in force.
		$work = $this->plan('6.1.2', $list)->read('notes', ['query' => 'nothing', 'category' => 'Work']);
		self::assertSame([2], array_column($work['notes'], 'id'));
		self::assertSame('No note title fits these words. These are the notes changed last in this category; choose one by its title. Entries the agent may not read are not shown.', $work['note']);
		// A search that a readable note fits is answered as before.
		self::assertSame([3], array_column($this->plan('6.1.2', $list)->read('notes', ['query' => 'budget'])['notes'], 'id'));
	}

	/** Instead of an empty list, the 20 notes changed last, and no more. */
	public function testASearchThatFitsNothingGivesTheNewestTwentyOnly(): void {
		$answer = $this->plan('6.1.2', self::list('6.1.2', 30))->read('notes', ['query' => 'nothing']);
		self::assertSame(range(1030, 1011), array_column($answer['notes'], 'id'));
		self::assertSame([false, 0, 'No note title fits these words. These are the notes changed last; choose one by its title.'], [$answer['complete'], $answer['withheld'], $answer['note']]);
		// With no notes at all, the list stays empty.
		self::assertSame([], $this->plan('6.1.2', [])->read('notes', ['query' => 'nothing'])['notes']);
	}

	/**
	 * Under class rules a note asked for by its ID is checked by its class first: in a protected folder it is refused,
	 * even in a share with download turned off, and without its file it is refused too. Its title does not come out.
	 */
	public function testUnderClassRulesANoteByItsIdIsCheckedByItsClassFirst(): void {
		$list = $this->protectedFolder();
		$this->files[1] = $this->file(1, 'SECRET-TEXT', false, folder: 'Secret');
		self::assertSame(403, $this->refused(fn () => $this->plan('6.1.2', $list)->read('notes', ['noteId' => 1])));
		unset($this->files[3]);
		self::assertSame(403, $this->refused(fn () => $this->plan('6.1.2', $list)->read('notes', ['noteId' => 3])));
		self::assertSame('Holiday text', $this->plan('6.1.2', $list)->read('notes', ['noteId' => 2])['text']);
	}

	/** One file in two places, one of them protected: the strictest class of all places counts, in the list and by ID. */
	public function testAFileInTwoPlacesHasTheStrictestClass(): void {
		$list = $this->protectedFolder();
		$this->files[2] = [$this->file(2, 'Holiday text'), $this->file(2, 'Holiday text', folder: 'Secret')];
		$answer = $this->plan('6.1.2', $list)->read('notes', []);
		self::assertSame([3], array_column($answer['notes'], 'id'));
		self::assertSame(2, $answer['withheld']);
		self::assertSame(403, $this->refused(fn () => $this->plan('6.1.2', $list)->read('notes', ['noteId' => 2])));
		$this->files[2] = [$this->file(2, 'Holiday text', folder: 'Secret'), $this->file(2, 'Holiday text')];
		self::assertSame(403, $this->refused(fn () => $this->plan('6.1.2', $list)->read('notes', ['noteId' => 2])));
	}

	/**
	 * Under class rules one answer checks at most 500 notes: of 3,000 whose files are not found, 500 are looked up, none
	 * is shown, and the note says "at least".
	 */
	public function testUnderClassRulesAnAnswerChecksAtMostFiveHundredNotes(): void {
		$this->protectedFolder();
		$answer = $this->plan('6.1.2', self::list('6.1.2', 3000))->read('notes', []);
		self::assertSame([], $answer['notes']);
		self::assertSame(500, $answer['withheld']);
		self::assertFalse($answer['complete']);
		self::assertSame('More notes match than the 0 shown, which are the ones changed last. Search the titles with query, or choose a category. '
			. 'At least 500 entries are not shown, because the configured policy does not let the assistant read them.', $answer['note']);
		self::assertCount(500, array_filter($this->lookedUp, static fn (int $id): bool => $id >= 1000));
	}

	/** The folders of the class rules are resolved once for an answer, not for each note. */
	public function testTheRuleFoldersAreResolvedOncePerAnswer(): void {
		$list = $this->protectedFolder();
		$this->plan('6.1.2', $list)->read('notes', []);
		self::assertSame([77], array_values(array_filter($this->lookedUp, static fn (int $id): bool => $id === 77)));
	}

	public function testANoteInAFolderTheAgentMayNotReadIsRefusedByItsId(): void {
		$list = $this->protectedFolder();
		self::assertSame(403, $this->refused(fn () => $this->plan('6.1.2', $list)->read('notes', ['noteId' => 1])));
		self::assertSame('Holiday text', $this->plan('6.1.2', $list)->read('notes', ['noteId' => 2])['text']);
	}

	/** Under class rules, a note whose file is not found cannot be checked, so it is not shown either. */
	public function testUnderClassRulesANoteWithoutItsFileIsNotShown(): void {
		$list = $this->protectedFolder();
		unset($this->files[3]);
		$answer = $this->plan('6.1.2', $list)->read('notes', []);
		self::assertSame([2], array_column($answer['notes'], 'id'));
		self::assertSame(2, $answer['withheld']);
	}

	/**
	 * Under class rules, the notes are checked newest first, and the check stops at 50 the agent may read: of 3,000 notes,
	 * 50 and the 2 left out on the way are looked up. The list goes on, so the note says "at least".
	 */
	public function testUnderClassRulesTheCheckStopsAtFiftyReadableNotes(): void {
		$this->protectedFolder();
		$list = self::list('6.1.2', 3000);
		foreach (range(3941, 4000) as $id) {
			$this->files[$id] = $this->file($id, 'Text ' . $id, folder: in_array($id, [4000, 3990], true) ? 'Secret' : '');
		}
		$answer = $this->plan('6.1.2', $list)->read('notes', []);
		$shown = array_values(array_diff(range(3999, 3949), [3990]));
		self::assertSame($shown, array_column($answer['notes'], 'id'));
		self::assertSame(2, $answer['withheld']);
		self::assertFalse($answer['complete']);
		self::assertSame('More notes match than the 50 shown, which are the ones changed last. Search the titles with query, or choose a category. '
			. 'At least 2 entries are not shown, because the configured policy does not let the assistant read them.', $answer['note']);
		self::assertSame(range(4000, 3949), array_values(array_filter($this->lookedUp, static fn (int $id): bool => $id >= 1000)));
	}

	/**
	 * A search fits a title with the whole phrase or at least half of its words. The best fit comes first, then the
	 * newest; a note with too few of the words is left out.
	 */
	public function testASearchFitsHalfTheWordsAndListsTheBestFitFirst(): void {
		$titles = [1 => 'The budget plan for 2027', 2 => 'Budget plan 2026', 3 => 'Budget plan 2027', 4 => 'Budget', 5 => 'Holiday plan'];
		$list = array_map(static fn (int $id): array => ['id' => $id, 'title' => $titles[$id], 'modified' => 1797800000 + $id] + self::list('6.1.2')[0], array_keys($titles));
		$answer = $this->plan('6.1.2', $list)->read('notes', ['query' => 'plan for the budget']);
		self::assertSame([1, 3, 2], array_column($answer['notes'], 'id'));
		// The phrase first, even before a newer note; then the most words.
		self::assertSame([3, 1, 5, 2], array_column($this->plan('6.1.2', $list)->read('notes', ['query' => 'plan 2027'])['notes'], 'id'));
		// Too few of the words: no note fits, so the notes changed last come instead.
		$none = $this->plan('6.1.2', $list)->read('notes', ['query' => 'travel budget policy']);
		self::assertSame([[5, 4, 3, 2, 1], 'No note title fits these words. These are the notes changed last; choose one by its title.'], [array_column($none['notes'], 'id'), $none['note']]);
	}

	/**
	 * Under class rules, `complete` says nothing of a match the agent may not read: two searches that differ only in a
	 * hidden title get the same answer. With 50 shown it is false; it is true only with fewer shown and fewer than 500
	 * checks.
	 */
	public function testUnderClassRulesASearchSaysNothingOfAHiddenMatchInComplete(): void {
		$this->protectedFolder();
		$list = [];
		foreach (range(1, 50) as $i) {
			$this->files[100 + $i] = $this->file(100 + $i, 'Text ' . $i);
			$list[] = ['id' => 100 + $i, 'title' => 'Budget ' . $i, 'category' => '', 'modified' => 1797800100 + $i] + self::list('6.1.2')[0];
		}
		$this->files[100] = $this->file(100, 'SECRET-TEXT', folder: 'Secret');
		$list[] = ['id' => 100, 'title' => 'Budget secret', 'category' => '', 'modified' => 1797800000] + self::list('6.1.2')[0];
		$with = $this->plan('6.1.2', $list)->read('notes', ['query' => 'budget secret']);
		$without = $this->plan('6.1.2', $list)->read('notes', ['query' => 'budget nothing']);
		unset($with['resource'], $without['resource']);
		self::assertSame($without, $with);
		self::assertCount(50, $with['notes']);
		self::assertFalse($with['complete']);
		self::assertStringNotContainsString('Budget secret', json_encode($with, JSON_THROW_ON_ERROR));
	}

	/** With download turned off, a note keeps the class its place gives it; it is not taken as standard. */
	public function testANoteWithDownloadOffKeepsItsClass(): void {
		$list = $this->protectedFolder();
		$this->sourceClasses = ['standard', 'protected'];
		$this->files[1] = $this->file(1, 'SECRET-TEXT', false, folder: 'Secret');
		$answer = $this->plan('6.1.2', $list)->read('notes', ['noteId' => 1]);
		self::assertNull($answer['text']);
		self::assertSame('protected', $answer['resource']['sourceClass']);
	}

	/** A search with more hits than one answer shows says that it shows the best fits. */
	public function testAPartOfASearchSaysItShowsTheBestFits(): void {
		$answer = $this->plan('6.1.2', self::list('6.1.2', 60))->read('notes', ['query' => 'note']);
		self::assertCount(50, $answer['notes']);
		self::assertSame('More notes match than the 50 shown, which fit the search best. Search the titles with query, or choose a category.', $answer['note']);
	}

	/** A note ID not in the list names the next step; a note ID that is not a number too. */
	public function testAnIdNotInTheListNamesTheNextStep(): void {
		$list = self::list('6.1.2');
		self::assertSame([404, 'This note is not among your notes. Call the tool without noteId to get the list with the IDs.'],
			self::problem(fn () => $this->plan('6.1.2', $list)->read('notes', ['noteId' => 999999])));
		self::assertSame([400, 'Use the ID from the list, as a number. Call the tool without noteId to get the list.'],
			self::problem(fn () => $this->plan('6.1.2', $list)->read('notes', ['noteId' => '1'])));
	}

	/** @return array{0: int, 1: string} the status and the text of a refusal */
	private static function problem(callable $read): array {
		try {
			$read();
		} catch (Problem $problem) {
			return [$problem->status, $problem->getMessage()];
		}
		self::fail('The read was not refused.');
	}

	/** A note with an odd date (0, below 0, out of range) is listed without a date; the list is answered. */
	public function testANoteWithAnOddDateIsListedWithoutADate(): void {
		$list = self::list('6.1.2', 4);
		$list[1]['modified'] = 0;
		$list[2]['modified'] = -1;
		$list[3]['modified'] = PHP_INT_MAX;
		$answer = $this->plan('6.1.2', $list)->read('notes', []);
		self::assertSame([1001, 1002, 1003, 1004], array_column($answer['notes'], 'id'));
		self::assertSame([gmdate('Y-m-d\\TH:i:s\\Z', $list[0]['modified']), null, null, null], array_column($answer['notes'], 'changed'));
	}

	/** Without class rules, and with a default class the agent may read, every note's file has it: none is looked up. */
	public function testWithoutClassRulesTheListLooksUpNoFile(): void {
		$answer = $this->plan('6.1.2', self::list('6.1.2', 3000))->read('notes', []);
		self::assertCount(50, $answer['notes']);
		self::assertSame(0, $answer['withheld']);
		self::assertSame(0, $this->lookups);
	}

	/** A field of an unexpected type is refused, in every version; an unknown field is dropped. */
	public function testAnUnexpectedShapeIsRefused(): void {
		$list = self::list('6.1.2');
		$list[0]['title'] = ['not' => 'a title'];
		self::assertSame(503, $this->refused(fn () => $this->plan('6.1.2', $list)->read('notes', [])));
	}

	/** Only the named arguments are taken. */
	public function testUnknownArgumentsAreRefused(): void {
		self::assertSame(400, $this->refused(fn () => $this->plan('6.1.2', self::list('6.1.2'))->read('notes', ['path' => '/Notes'])));
		self::assertSame(400, $this->refused(fn () => $this->plan('6.1.2', self::list('6.1.2'))->read('notes', ['part' => 2])));
	}

	/** The status a read is refused with. */
	private function refused(callable $read): int {
		try {
			$read();
		} catch (Problem $problem) {
			return $problem->status;
		}
		self::fail('The read was not refused.');
	}
}
