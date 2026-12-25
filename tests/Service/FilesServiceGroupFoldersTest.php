<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_FullTextSearch\Tests\Service;

use OC\SystemTag\SystemTagManager;
use OC\SystemTag\SystemTagObjectMapper;
use OCA\Files_FullTextSearch\ConfigLexicon;
use OCA\Files_FullTextSearch\Model\FilesDocument;
use OCA\Files_FullTextSearch\Service\ConfigService;
use OCA\Files_FullTextSearch\Service\ExtensionService;
use OCA\Files_FullTextSearch\Service\ExternalFilesService;
use OCA\Files_FullTextSearch\Service\FilesService;
use OCA\Files_FullTextSearch\Service\LocalFilesService;
use OCA\Files_FullTextSearch\Service\SearchService;
use OCA\Files_FullTextSearch\Tests\GroupFoldersTestCase;
use OCA\FullTextSearch\Model\Index;
use OCA\FullTextSearch\Model\SearchRequest;
use OCA\FullTextSearch\Model\SearchResult;
use OCA\GroupFolders\ACL\ACLManagerFactory;
use OCA\GroupFolders\ACL\Rule;
use OCA\GroupFolders\ACL\RuleManager;
use OCA\GroupFolders\ACL\UserMapping\UserMapping;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Comments\ICommentsManager;
use OCP\Constants;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\ISetupManager;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\IDocumentAccess;
use OCP\FullTextSearch\Model\IIndex;
use OCP\FullTextSearch\Model\IIndexOptions;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

#[Group('DB')]
class FilesServiceGroupFoldersTest extends GroupFoldersTestCase {
	private FilesService $service;
	/** @var array<string, Index> document id => its row in the index */
	private array $indexes = [];
	/** @var array<string, IDocumentAccess> document id => the access it was last written with */
	private array $written = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->startProcess();
	}

	/**
	 * The services keep the groupfolders they loaded and the mounts their rules: each index run and each cron run starts
	 * with new ones.
	 */
	private function startProcess(bool $groupFoldersEnabled = true): void {
		Server::get(ISetupManager::class)->tearDown();
		$this->written = [];
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueInt')
			->willReturnCallback(static fn (string $key): int => match ($key) {
				ConfigLexicon::FILES_CHUNK_SIZE => FilesService::CHUNK_TREE_SIZE,
				default => 0,
			});
		$appConfig->method('getAppValueBool')
			->willReturnCallback(static fn (string $key): bool => $key === ConfigLexicon::FILES_GROUP_FOLDERS && $groupFoldersEnabled);
		$commentsManager = $this->createMock(ICommentsManager::class);
		$commentsManager->method('getForObject')->willReturn([]);

		$this->service = new FilesService(
			rootFolder: $this->rootFolder,
			appManager: $this->createMock(IAppManager::class),
			appConfig: $appConfig,
			userManager: Server::get(IUserManager::class),
			shareManager: $this->createMock(IShareManager::class),
			urlGenerator: $this->createMock(IURLGenerator::class),
			commentsManager: $commentsManager,
			systemTagObjectMapper: $this->createMock(SystemTagObjectMapper::class),
			systemTagManager: $this->createMock(SystemTagManager::class),
			configService: new ConfigService($appConfig),
			localFilesService: Server::get(LocalFilesService::class),
			externalFilesService: $this->createMock(ExternalFilesService::class),
			groupFoldersService: $this->createGroupFoldersService($groupFoldersEnabled),
			extensionService: $this->createMock(ExtensionService::class),
			fullTextSearchManager: $this->createMock(IFullTextSearchManager::class),
			userMountCache: Server::get(IUserMountCache::class),
			logger: $this->createMock(LoggerInterface::class),
		);
	}

	private function createGroupFolderWithContent(bool $acl = false): void {
		$this->createGroupFolder('ffts_docs', acl: $acl);
		$folder = $this->getFolder(self::ALICE, 'ffts_docs');
		$folder->newFile('a.txt', 'content');
		$folder->newFolder('sub')->newFile('b.txt', 'content');
	}

	/**
	 * @return list<string>
	 */
	private function getChunks(string $userId): array {
		$options = $this->createMock(IIndexOptions::class);
		$options->method('getOption')->with('path', '/')->willReturn('/');

		return array_values(array_filter(
			$this->service->getChunksFromUser($userId, $options),
			static fn (string $chunk): bool => str_starts_with($chunk, '/ffts_docs')
		));
	}

	/**
	 * @return array<string, string> path => source of the documents within the groupfolder
	 */
	private function getDocuments(string $userId): array {
		$this->getFolder($userId, '');

		$documents = [];
		foreach ($this->service->getFilesFromUser($userId, '/') as $document) {
			$this->assertInstanceOf(FilesDocument::class, $document);
			if (str_starts_with($document->getPath(), 'ffts_docs')) {
				$documents[$document->getPath()] = $document->getSource();
			}
		}
		ksort($documents);

		return $documents;
	}

	public function testGroupFolderIsChunkedForFirstUserOnly(): void {
		$this->createGroupFolderWithContent();

		$this->assertSame(['/ffts_docs/a.txt', '/ffts_docs/sub'], $this->getChunks(self::ALICE));
		$this->assertSame([], $this->getChunks(self::BOB));
	}

	public function testGroupFolderDocumentsAreGeneratedForFirstUserOnly(): void {
		$this->createGroupFolderWithContent();

		$expected = [
			'ffts_docs' => ConfigLexicon::FILES_GROUP_FOLDERS,
			'ffts_docs/a.txt' => ConfigLexicon::FILES_GROUP_FOLDERS,
			'ffts_docs/sub' => ConfigLexicon::FILES_GROUP_FOLDERS,
			'ffts_docs/sub/b.txt' => ConfigLexicon::FILES_GROUP_FOLDERS,
		];
		$this->assertSame($expected, $this->getDocuments(self::ALICE));
		$this->assertSame([], $this->getDocuments(self::BOB));
	}

	public function testGroupFolderWithAclIsCrawledForEveryUser(): void {
		$this->createGroupFolderWithContent(acl: true);

		$this->assertSame(['/ffts_docs/a.txt', '/ffts_docs/sub'], $this->getChunks(self::ALICE));
		$this->assertSame(['/ffts_docs/a.txt', '/ffts_docs/sub'], $this->getChunks(self::BOB));

		$expected = [
			'ffts_docs' => ConfigLexicon::FILES_GROUP_FOLDERS,
			'ffts_docs/a.txt' => ConfigLexicon::FILES_GROUP_FOLDERS,
			'ffts_docs/sub' => ConfigLexicon::FILES_GROUP_FOLDERS,
			'ffts_docs/sub/b.txt' => ConfigLexicon::FILES_GROUP_FOLDERS,
		];
		$this->assertSame($expected, $this->getDocuments(self::ALICE));
		$this->assertSame($expected, $this->getDocuments(self::BOB));
	}

	public function testReleasedGroupFolderIsCrawledByNextUser(): void {
		$this->createGroupFolderWithContent();

		$this->getChunks(self::ALICE);
		$this->service->releaseCrawledGroupFolders(self::ALICE);

		$this->assertSame(['/ffts_docs/a.txt', '/ffts_docs/sub'], $this->getChunks(self::BOB));
		$this->assertSame([], $this->getChunks(self::ALICE));
	}

	/**
	 * Crawls the home of a user as `occ fulltextsearch:index` does: only the documents that are not up to date are written.
	 */
	private function crawl(string $userId): void {
		$this->getFolder($userId, '');
		foreach ($this->service->getFilesFromUser($userId, '/') as $document) {
			$index = $this->indexes[$document->getId()] ?? null;
			$document->setIndex($index ?? new Index('files', $document->getId()));
			if ($index === null || !$this->service->isDocumentUpToDate($document)) {
				$this->service->generateDocument($document);
				$this->write($document);
			}
		}
	}

	/**
	 * Updates a document as the cron job of fulltextsearch does after an event on its file.
	 */
	private function update(string $documentId): void {
		$this->indexes[$documentId]->setStatus(IIndex::INDEX_META);
		$this->write($this->service->updateDocument($this->indexes[$documentId]));
	}

	private function write(FilesDocument $document): void {
		$index = $document->getIndex();
		$this->assertFalse($index->isStatus(IIndex::INDEX_IGNORE), 'the document of ' . $document->getPath() . ' was not generated');
		if ($index->isStatus(IIndex::INDEX_REMOVE)) {
			unset($this->indexes[$document->getId()]);
			return;
		}

		$index->setOwnerId($index->getOwnerId() ?: $document->getAccess()->getOwnerId());
		$index->setStatus(IIndex::INDEX_OK, true)->setLastIndex();
		$this->indexes[$document->getId()] = $index;
		$this->written[$document->getId()] = $document->getAccess();
	}

	/**
	 * @return list<string> the groups the document was written with since the process started
	 */
	private function writtenGroups(string $documentId): array {
		$this->assertArrayHasKey($documentId, $this->written, 'the document was not written');
		$groups = $this->written[$documentId]->getGroups();
		sort($groups);

		return $groups;
	}

	private function move(string $path, string $target): void {
		self::loginAsUser(self::ALICE);
		$home = $this->getFolder(self::ALICE, '');
		$home->get($path)->move($home->getPath() . '/' . $target);
		self::logout();
	}

	private function share(string $path, string $userId): void {
		$shareManager = Server::get(IShareManager::class);
		$shareManager->createShare($shareManager->newShare()
			->setNode($this->rootFolder->getUserFolder(self::ALICE)->get($path))
			->setShareType(IShare::TYPE_USER)
			->setSharedWith($userId)
			->setSharedBy(self::ALICE)
			->setPermissions(Constants::PERMISSION_READ));
	}

	private function denyRead(string $userId, int $fileId): void {
		Server::get(RuleManager::class)->saveRule(
			new Rule(new UserMapping('user', $userId), $fileId, Constants::PERMISSION_READ, 0)
		);
		// groupfolders keeps the rules of a user for the whole process
		Server::get(ACLManagerFactory::class)->getACLManager(Server::get(IUserManager::class)->get($userId))->flush();
	}

	private function fileId(string $path): string {
		return (string)$this->getFolder(self::ALICE, '')->get($path)->getId();
	}

	public function testDocumentsIndexedWithTheOptionOffGetTheGroupsOnceItIsOn(): void {
		$this->createGroupFolderWithContent();
		$file = $this->fileId('ffts_docs/sub/b.txt');

		$this->startProcess(groupFoldersEnabled: false);
		$this->crawl(self::BOB);
		$this->assertSame([], $this->writtenGroups($file));

		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertSame([self::GROUP], $this->writtenGroups($file));

		$this->startProcess();
		$this->crawl(self::BOB);
		$this->assertArrayNotHasKey($file, $this->written, 'an up-to-date document is not written again');

		$this->startProcess(groupFoldersEnabled: false);
		$this->crawl(self::BOB);
		$this->assertSame([], $this->writtenGroups($file));

		$this->startProcess();
		$this->crawl(self::BOB);
		$this->assertSame([self::GROUP], $this->writtenGroups($file));
	}

	public function testChangedGroupsOfTheFolderReachItsIndexedDocuments(): void {
		$folderId = $this->createGroupFolder('ffts_docs');
		$this->getFolder(self::ALICE, 'ffts_docs')->newFile('a.txt', 'content');
		$file = $this->fileId('ffts_docs/a.txt');
		$this->crawl(self::ALICE);
		$this->assertSame([self::GROUP], $this->writtenGroups($file));

		$this->folderManager->addApplicableGroup($folderId, self::OTHER_GROUP);
		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertSame([self::GROUP, self::OTHER_GROUP], $this->writtenGroups($file));

		// the same groups, in another order in the database
		$this->folderManager->removeApplicableGroup($folderId, self::GROUP);
		$this->folderManager->addApplicableGroup($folderId, self::GROUP);
		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertArrayNotHasKey($file, $this->written, 'an up-to-date document is not written again');

		$this->folderManager->removeApplicableGroup($folderId, self::GROUP);
		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertSame([self::OTHER_GROUP], $this->writtenGroups($file));
	}

	public function testOptionsOfAFolderWithManyGroupsFitTheirColumn(): void {
		$folderId = $this->createGroupFolder('ffts_docs');
		for ($i = 0; $i < 20; $i++) {
			$this->folderManager->addApplicableGroup($folderId, str_pad('ffts_' . $i . '_', 64, 'x'));
		}
		$file = $this->fileId('ffts_docs');
		$this->crawl(self::ALICE);

		// oc_fulltextsearch_index.options is a string of 511 characters
		$this->assertLessThanOrEqual(511, strlen(json_encode($this->indexes[$file]->getOptions())));
		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertArrayNotHasKey($file, $this->written, 'an up-to-date document is not written again');
	}

	public function testFileSharedOutOfTheFolderKeepsTheGroupsWhoeverIsCrawledFirst(): void {
		$this->createGroupFolderWithContent();
		$this->share('ffts_docs/a.txt', self::OUTSIDER);
		$file = $this->fileId('ffts_docs/a.txt');

		$this->crawl(self::OUTSIDER);
		$this->assertSame([self::GROUP], $this->writtenGroups($file));
		$this->assertSame([self::OUTSIDER], $this->written[$file]->getUsers());

		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertArrayNotHasKey($file, $this->written, 'both accounts index the same document');
	}

	public function testFileMovedIntoTheFolderGetsTheGroups(): void {
		$this->createGroupFolder('ffts_docs');
		$this->getFolder(self::ALICE, '')->newFile('ffts_moved.txt', 'content');
		$file = $this->fileId('ffts_moved.txt');
		$this->crawl(self::ALICE);
		$this->assertSame([], $this->writtenGroups($file));
		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertArrayNotHasKey($file, $this->written, 'an up-to-date document is not written again');

		$this->move('ffts_moved.txt', 'ffts_docs/ffts_moved.txt');
		$this->assertSame($file, $this->fileId('ffts_docs/ffts_moved.txt'));
		$this->startProcess();
		$this->update($file);
		$this->assertSame([self::GROUP], $this->writtenGroups($file));
	}

	public function testSubfolderMovedToAnotherTeamFolderGetsItsGroups(): void {
		$this->createGroupFolderWithContent();
		$this->createGroupFolder('ffts_target', self::OTHER_GROUP);
		$file = $this->fileId('ffts_docs/sub/b.txt');
		$this->crawl(self::ALICE);
		$this->assertSame([self::GROUP], $this->writtenGroups($file));

		$this->move('ffts_docs/sub', 'ffts_target/sub');
		$this->assertSame($file, $this->fileId('ffts_target/sub/b.txt'));
		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertSame([self::OTHER_GROUP], $this->writtenGroups($file));

		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertArrayNotHasKey($file, $this->written, 'an up-to-date document is not written again');
	}

	/** The cron job picks an account from the groups of the folder that the row of the index names. */
	public function testSubfolderMovedToATeamFolderWithTheSameGroupsIsWrittenAgain(): void {
		$this->createGroupFolderWithContent();
		$this->createGroupFolder('ffts_target');
		$file = $this->fileId('ffts_docs/sub/b.txt');
		$this->crawl(self::ALICE);

		$this->move('ffts_docs/sub', 'ffts_target/sub');
		$this->startProcess();
		$this->crawl(self::ALICE);
		$this->assertSame([self::GROUP], $this->writtenGroups($file));
	}

	public function testFileMovedOutOfTheFolderByAnotherMemberFollowsThatMember(): void {
		$this->createGroupFolderWithContent();
		$file = $this->fileId('ffts_docs/a.txt');
		$this->crawl(self::BOB);
		$this->assertSame(self::BOB, $this->indexes[$file]->getOwnerId());

		$this->move('ffts_docs/a.txt', 'ffts_moved.txt');
		$this->startProcess();
		$this->update($file);
		$this->assertArrayHasKey($file, $this->indexes);
		$this->assertSame(self::ALICE, $this->indexes[$file]->getOwnerId());
		$this->assertSame(self::ALICE, $this->written[$file]->getOwnerId());
		$this->assertSame([], $this->writtenGroups($file));
		$this->assertSame([], $this->written[$file]->getUsers());
	}

	public function testDocumentOutlivesTheMembershipOfTheAccountThatIndexedIt(): void {
		$this->createGroupFolderWithContent();
		$file = $this->fileId('ffts_docs/a.txt');
		$this->crawl(self::BOB);

		Server::get(IGroupManager::class)->get(self::GROUP)->removeUser(Server::get(IUserManager::class)->get(self::BOB));
		$this->getFolder(self::ALICE, 'ffts_docs')->get('a.txt')->putContent('changed');
		$this->startProcess();
		$this->update($file);
		$this->assertArrayHasKey($file, $this->indexes);
		$this->assertSame([self::GROUP], $this->writtenGroups($file));
		$this->assertSame(self::ALICE, $this->written[$file]->getOwnerId());
	}

	public function testDocumentOfAFileThatNobodyHasIsRemoved(): void {
		$this->createGroupFolderWithContent();
		$file = $this->fileId('ffts_docs/a.txt');
		$this->crawl(self::BOB);

		$this->getFolder(self::ALICE, 'ffts_docs')->get('a.txt')->delete();
		$this->startProcess();
		$this->update($file);
		$this->assertArrayNotHasKey($file, $this->indexes);
	}

	public function testResultsHoldOnlyWhatTheReaderMayRead(): void {
		$this->createGroupFolderWithContent(acl: true);
		$file = $this->fileId('ffts_docs/sub/b.txt');
		$this->crawl(self::BOB);
		$this->denyRead(self::BOB, (int)$this->fileId('ffts_docs/sub'));

		// the account that indexed the document lost it to the ACL: the others keep finding it
		$this->startProcess();
		$this->update($file);
		$this->assertSame([self::GROUP], $this->writtenGroups($file));

		$this->assertSame(['ffts_docs/sub/b.txt'], $this->search(self::ALICE, $file));
		$this->assertSame([], $this->search(self::BOB, $file));
		$this->assertSame([], $this->search(self::OUTSIDER, $file));
	}

	/**
	 * @return list<string> the titles a user is shown when the platform answers with this document
	 */
	private function search(string $userId, string $documentId): array {
		$this->getFolder($userId, '');
		$service = new SearchService(
			$this->createMock(IMimeTypeDetector::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(IAppConfig::class),
			$this->service,
			$this->createMock(IConfig::class),
			$this->createMock(ExtensionService::class),
			$this->createMock(LoggerInterface::class),
		);
		$request = new SearchRequest();
		$request->setAuthor($userId);
		$result = new SearchResult($request);
		$result->setDocuments([new FilesDocument('files', $documentId)]);
		$service->improveSearchResult($result);

		return array_map(static fn (FilesDocument $document): string => $document->getTitle(), $result->getDocuments());
	}
}
