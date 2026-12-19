<?php

declare(strict_types=1);

namespace Jbaron\FalWebdav\Driver;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Resource\Capabilities;
use TYPO3\CMS\Core\Resource\Driver\AbstractHierarchicalFilesystemDriver;
use TYPO3\CMS\Core\Resource\Exception\FileOperationErrorException;
use TYPO3\CMS\Core\Resource\Exception\ResourceDoesNotExistException;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;

class WebdavDriver extends AbstractHierarchicalFilesystemDriver
{
    public const DRIVER_KEY = 'Jbaron.FalWebdav';

    private const CONFIG_WEBDAV_URL = 'webdav_url';
    private const CONFIG_PUBLIC_URL = 'public_url';

    private const ROOT_FOLDER_ID = '/';
    private const DEFAULT_FOLDER_ID = '/user_upload/';

    private LoggerInterface $logger;
    private readonly WebdavClientFactory $webdavClientFactory;
    private WebdavClient $webdavClient;

    /**
     * @var array<string>
     */
    private array $tempfileNames = [];

    public function __construct(array $configuration = [])
    {
        parent::__construct($configuration);

        $this->capabilities = new Capabilities(
            Capabilities::CAPABILITY_BROWSABLE
            | Capabilities::CAPABILITY_PUBLIC
            | Capabilities::CAPABILITY_WRITABLE
        );

        $this->webdavClientFactory = GeneralUtility::makeInstance(WebdavClientFactory::class);
    }

    public function __destruct()
    {
        foreach ($this->tempfileNames as $tempfileName) {
            @unlink($tempfileName);
        }
    }

    public function processConfiguration(): void
    {
        $this->webdavClient = $this->webdavClientFactory->createWebdavClient(
            $this->configuration[self::CONFIG_WEBDAV_URL],
            $this->configuration[self::CONFIG_PUBLIC_URL]
        );
    }

    public function initialize(): void
    {
        $this->logger = GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__);
    }

    public function mergeConfigurationCapabilities(Capabilities $capabilities): Capabilities
    {
        $this->capabilities->and($capabilities);
        return $this->capabilities;
    }

    public function isCaseSensitiveFileSystem(): bool
    {
        return true;
    }

    /**
     * All names are allowed, they are stored as they are.
     *
     * @param string $charset Only passed by TYPO3 13, 14 removed it.
     */
    public function sanitizeFileName(string $fileName, string $charset = ''): string
    {
        return $fileName;
    }

    public function getRootLevelFolder(): string
    {
        return $this->canonicalizeAndCheckFolderIdentifier(static::ROOT_FOLDER_ID);
    }

    public function getDefaultFolder(): string
    {
        return $this->canonicalizeAndCheckFolderIdentifier(static::DEFAULT_FOLDER_ID);
    }

    public function getPublicUrl(string $identifier): string
    {
        return $this->webdavClient->getPublicUrl($this->canonicalizeAndCheckFileIdentifier($identifier));
    }

    public function createFolder(string $newFolderName, string $parentFolderIdentifier = '', bool $recursive = false): string
    {
        $newFolderPath = $this->getFolderIdentifierFromParentFolderAndFolderName(
            $parentFolderIdentifier,
            $newFolderName
        );

        $newFolderPath = $this->webdavClient->createFolder($newFolderPath);
        if (null === $newFolderPath) {
            throw new FileOperationErrorException(
                'Could not create folder.',
                1669558067
            );
        }
        return $newFolderPath;
    }

    public function renameFolder(string $folderIdentifier, string $newName): array
    {
        $folderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($folderIdentifier);
        $oldFolderParentIdentifier = $this->getParentFolderIdentifierOfIdentifier($folderIdentifier);
        $newFolderIdentifier = $this->getFolderIdentifierFromParentFolderAndFolderName(
            $oldFolderParentIdentifier,
            $newName
        );

        $success = $this->webdavClient->move($folderIdentifier, $newFolderIdentifier);
        if (!$success) {
            throw new FileOperationErrorException(
                'Could not move folder.',
                1643145995
            );
        }

        $identifierMap = [];
        foreach ($this->webdavClient->getDescendantPaths($newFolderIdentifier, true) ?? [] as $path => $pathType) {
            $oldIdentifier = $folderIdentifier . \substr($path, \strlen($newFolderIdentifier));
            $identifierMap[$oldIdentifier] = $path;
        }
        return $identifierMap;
    }

    public function deleteFolder(string $folderIdentifier, bool $deleteRecursively = false): bool
    {
        $folderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($folderIdentifier);
        if ($deleteRecursively || $this->isFolderEmpty($folderIdentifier)) {
            return $this->webdavClient->delete($folderIdentifier);
        }
        return false;
    }

    public function fileExists(string $fileIdentifier): bool
    {
        $fileIdentifier = $this->canonicalizeAndCheckFileIdentifier($fileIdentifier);
        if (self::ROOT_FOLDER_ID === $fileIdentifier) {
            return false;
        }

        return $this->webdavClient->pathExists($fileIdentifier);
    }

    public function folderExists(string $folderIdentifier): bool
    {
        $folderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($folderIdentifier);
        if (self::ROOT_FOLDER_ID === $folderIdentifier) {
            return true;
        }
        return $this->webdavClient->pathExists($folderIdentifier);
    }

    public function isFolderEmpty(string $folderIdentifier): bool
    {
        $folderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($folderIdentifier);
        return $this->webdavClient->isFolderEmpty($folderIdentifier);
    }

    public function addFile(string $localFilePath, string $targetFolderIdentifier, string $newFileName = '', bool $removeOriginal = true): string
    {
        $fileName = '' === $newFileName ? \basename($localFilePath) : $newFileName;
        $newFileIdentifier = $this->getFileIdentifierFromParentFolderAndFileName($targetFolderIdentifier, $fileName);

        $fileHandle = \fopen($localFilePath, 'rb');
        if (false === $fileHandle) {
            $this->logger->error(
                'Could not open local file for storing in FAL.',
                [
                    'localFilePath' => $localFilePath,
                ]
            );
            throw new FileOperationErrorException(
                \sprintf('Could not open local file "%s" for storing it in FAL.', $localFilePath),
                1795427381
            );
        }
        $result = $this->webdavClient->uploadFile($newFileIdentifier, $fileHandle);
        if (!$result) {
            throw new FileOperationErrorException(
                'Uploading local file failed.',
                1643260717
            );
        }

        $closed = $this->closeIfStillOpen($fileHandle);
        if (!$closed) {
            $this->logger->notice(
                'Failed to close local file after upload',
                [
                    'localFilePath' => $localFilePath,
                ]
            );
        }

        if ($removeOriginal) {
            if (!\is_writable($localFilePath)) {
                throw new FileOperationErrorException(
                    \sprintf(
                        'Cannot write file "%s" to remove it from the file system after adding it to the storage.',
                        $localFilePath
                    ),
                    1578465610
                );
            }
            \unlink($localFilePath);
        }

        return $newFileIdentifier;
    }

    public function createFile(string $fileName, string $parentFolderIdentifier): string
    {
        $newFileIdentifier = $this->getFileIdentifierFromParentFolderAndFileName($parentFolderIdentifier, $fileName);

        $fileHandle = \fopen('php://memory', 'rw');
        if (false === $fileHandle) {
            throw new FileOperationErrorException(
                'Could not open memory stream containing nothing for storing it in FAL.',
                1797674402
            );
        }
        $written = \fwrite($fileHandle, '');
        if (false === $written) {
            throw new FileOperationErrorException(
                'Could not write empty string to memory stream.',
                1797674403
            );
        }
        $seeked = \fseek($fileHandle, 0);
        if (-1 === $seeked) {
            throw new FileOperationErrorException(
                'Could not seek memory stream.',
                1797674404
            );
        }

        $result = $this->webdavClient->uploadFile($newFileIdentifier, $fileHandle);
        if (!$result) {
            throw new FileOperationErrorException(
                \sprintf('Could not create file "%s".', $newFileIdentifier),
                1797674401
            );
        }

        $closed = $this->closeIfStillOpen($fileHandle);
        if (!$closed) {
            $this->logger->notice('Failed to close local file after upload');
        }

        return $newFileIdentifier;
    }

    public function copyFileWithinStorage(string $fileIdentifier, string $targetFolderIdentifier, string $fileName): string
    {
        $fileIdentifier = $this->canonicalizeAndCheckFileIdentifier($fileIdentifier);
        $newFileIdentifier = $this->getFileIdentifierFromParentFolderAndFileName($targetFolderIdentifier, $fileName);

        if (!$this->webdavClient->copy($fileIdentifier, $newFileIdentifier)) {
            throw new FileOperationErrorException(
                \sprintf('Could not copy file "%s" to "%s".', $fileIdentifier, $newFileIdentifier),
                1795427382
            );
        }

        return $newFileIdentifier;
    }

    public function renameFile(string $fileIdentifier, string $newName): string
    {
        $fileIdentifier = $this->canonicalizeAndCheckFileIdentifier($fileIdentifier);

        $filesDirectory = $this->canonicalizeAndCheckFolderIdentifier(
            $this->getParentFolderIdentifierOfIdentifier($fileIdentifier)
        );
        $newFileIdentifier = $this->getFileIdentifierFromParentFolderAndFileName($filesDirectory, $newName);

        if (!$this->webdavClient->move($fileIdentifier, $newFileIdentifier)) {
            throw new FileOperationErrorException(
                \sprintf('Could not rename file "%s" to "%s".', $fileIdentifier, $newFileIdentifier),
                1795427383
            );
        }

        return $newFileIdentifier;
    }

    public function replaceFile(string $fileIdentifier, string $localFilePath): bool
    {
        $fileIdentifier = $this->canonicalizeAndCheckFileIdentifier($fileIdentifier);
        return -1 !== $this->setFileContents($fileIdentifier, \file_get_contents($localFilePath));
    }

    public function deleteFile(string $fileIdentifier): bool
    {
        $fileIdentifier = $this->canonicalizeAndCheckFileIdentifier($fileIdentifier);

        return $this->webdavClient->delete($fileIdentifier);
    }

    public function hash(string $fileIdentifier, string $hashAlgorithm): string
    {
        return \hash($hashAlgorithm, $this->getFileContents($fileIdentifier));
    }

    public function moveFileWithinStorage(string $fileIdentifier, string $targetFolderIdentifier, string $newFileName): string
    {
        $fileIdentifier = $this->canonicalizeAndCheckFileIdentifier($fileIdentifier);
        $newFileIdentifier = $this->getFileIdentifierFromParentFolderAndFileName($targetFolderIdentifier, $newFileName);

        if (!$this->webdavClient->move($fileIdentifier, $newFileIdentifier)) {
            throw new FileOperationErrorException(
                \sprintf('Could not move file "%s" to "%s".', $fileIdentifier, $newFileIdentifier),
                1795427384
            );
        }

        return $newFileIdentifier;
    }

    public function moveFolderWithinStorage(string $sourceFolderIdentifier, string $targetFolderIdentifier, string $newFolderName): array
    {
        $sourceFolderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($sourceFolderIdentifier);
        $targetFolderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($targetFolderIdentifier);
        $targetFolder = $this->getFolderIdentifierFromParentFolderAndFolderName($targetFolderIdentifier, $newFolderName);

        $success = $this->webdavClient->move($sourceFolderIdentifier, $targetFolder);

        if (!$success) {
            throw new FileOperationErrorException(
                'Could not move folder.',
                1643145995
            );
        }

        $identifierMap = [];
        foreach ($this->webdavClient->getDescendantPaths($targetFolder, true) ?? [] as $path => $pathType) {
            $oldIdentifier = $sourceFolderIdentifier . \substr($path, \strlen($targetFolder));
            $identifierMap[$oldIdentifier] = $path;
        }
        return $identifierMap;
    }

    public function copyFolderWithinStorage(string $sourceFolderIdentifier, string $targetFolderIdentifier, string $newFolderName): bool
    {
        $sourceFolderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($sourceFolderIdentifier);
        $targetFolder = $this->getFolderIdentifierFromParentFolderAndFolderName(
            $targetFolderIdentifier,
            $newFolderName
        );

        return $this->webdavClient->copy($sourceFolderIdentifier, $targetFolder);
    }

    public function getFileContents(string $fileIdentifier): string
    {
        $fileIdentifier = $this->canonicalizeAndCheckFileIdentifier($fileIdentifier);

        return $this->webdavClient->get($fileIdentifier);
    }

    public function setFileContents(string $fileIdentifier, string $contents): int
    {
        $fileIdentifier = $this->canonicalizeAndCheckFileIdentifier($fileIdentifier);

        $fileHandle = \fopen('php://memory', 'rw');
        if (false === $fileHandle) {
            $this->logger->error('Could not open memory stream for uploading it to webdav.');
            return -1;
        }
        $written = \fwrite($fileHandle, $contents);
        if (false === $written || $written !== \strlen($contents)) {
            $this->logger->error('Could not write string to memory stream.');
            return -1;
        }
        $seeked = \fseek($fileHandle, 0);
        if (-1 === $seeked) {
            $this->logger->error('Could not seek memory stream.');
            return -1;
        }

        $result = $this->webdavClient->uploadFile($fileIdentifier, $fileHandle);
        if (!$result) {
            $this->logger->notice('Failed to upload file contents.');
            return -1;
        }

        $closed = $this->closeIfStillOpen($fileHandle);
        if (!$closed) {
            $this->logger->notice('Failed to close local file after upload');
        }
        return $written;
    }

    public function fileExistsInFolder(string $fileName, string $folderIdentifier): bool
    {
        $fileIdentifier = $this->getFileIdentifierFromParentFolderAndFileName($folderIdentifier, $fileName);
        return $this->fileExists($fileIdentifier);
    }

    public function folderExistsInFolder(string $folderName, string $folderIdentifier): bool
    {
        $completeFolderIdentifier = $this->getFolderIdentifierFromParentFolderAndFolderName(
            $folderIdentifier,
            $folderName
        );

        return $this->folderExists($completeFolderIdentifier);
    }

    public function getFileForLocalProcessing(string $fileIdentifier, bool $writable = true): string
    {
        $fileContents = $this->getFileContents($fileIdentifier);
        $temporaryFileName = $this->getTemporaryFileName($fileIdentifier);
        $result = \file_put_contents($temporaryFileName, $fileContents);
        if (false === $result) {
            $this->logger->error(
                'Failed to write file to local file for processing.',
                [
                    'temporaryFileName' => $temporaryFileName,
                ]
            );
            throw new FileOperationErrorException(
                'Failed to write file to local file for processing.',
                1643140785
            );
        }

        $this->logger->debug(
            'Got file for local processing',
            [
                'file' => $fileIdentifier,
                'tempPath' => $temporaryFileName,
                'downloadedSize' => \filesize($temporaryFileName),
            ]
        );

        return $temporaryFileName;
    }

    public function getPermissions(string $identifier): array
    {
        return [
            'r' => true,
            'w' => true,
        ];
    }

    public function dumpFileContents(string $identifier): void
    {
        echo $this->getFileContents($identifier);
    }

    public function isWithin(string $folderIdentifier, string $identifier): bool
    {
        $folderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($folderIdentifier);

        return \str_starts_with($identifier, $folderIdentifier);
    }

    public function getFileInfoByIdentifier(string $fileIdentifier, array $propertiesToExtract = []): array
    {
        $fileIdentifier = $this->canonicalizeAndCheckFileIdentifier($fileIdentifier);

        return $this->extractFileInformation($fileIdentifier, $propertiesToExtract);
    }

    public function getFolderInfoByIdentifier(string $folderIdentifier): array
    {
        $folderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($folderIdentifier);

        $folderInfo = [
            'identifier' => $folderIdentifier,
            'name' => \basename($folderIdentifier),
            'storage' => $this->storageUid
        ];

        $this->logger->debug('Folder info', ['folderId' => $folderIdentifier, 'info' => $folderInfo]);

        return $folderInfo;
    }

    public function getFileInFolder(string $fileName, string $folderIdentifier): string
    {
        return $this->getFileIdentifierFromParentFolderAndFileName($folderIdentifier, $fileName);
    }

    public function getFilesInFolder(
        string $folderIdentifier,
        int $start = 0,
        int $numberOfItems = 0,
        bool $recursive = false,
        array $filenameFilterCallbacks = [],
        string $sort = '',
        bool $sortRev = false
    ): array {
        return $this->listItems(
            $folderIdentifier,
            'file',
            $start,
            $numberOfItems,
            $recursive,
            $filenameFilterCallbacks,
            $sort,
            $sortRev
        );
    }

    public function getFolderInFolder(string $folderName, string $folderIdentifier): string
    {
        return $this->getFolderIdentifierFromParentFolderAndFolderName($folderIdentifier, $folderName);
    }

    public function getFoldersInFolder(
        string $folderIdentifier,
        int $start = 0,
        int $numberOfItems = 0,
        bool $recursive = false,
        array $folderNameFilterCallbacks = [],
        string $sort = '',
        bool $sortRev = false
    ): array {
        return $this->listItems(
            $folderIdentifier,
            'directory',
            $start,
            $numberOfItems,
            $recursive,
            $folderNameFilterCallbacks,
            $sort,
            $sortRev
        );
    }

    public function countFilesInFolder(
        string $folderIdentifier,
        bool $recursive = false,
        array $filenameFilterCallbacks = []
    ): int {
        return \count(
            $this->getFilesInFolder($folderIdentifier, 0, 0, $recursive, $filenameFilterCallbacks)
        );
    }

    public function countFoldersInFolder(
        string $folderIdentifier,
        bool $recursive = false,
        array $folderNameFilterCallbacks = []
    ): int {
        return \count(
            $this->getFoldersInFolder($folderIdentifier, 0, 0, $recursive, $folderNameFilterCallbacks)
        );
    }

    /**
     * Lists files or folders like TYPO3's LocalDriver: filters, then sorts, then paginates.
     *
     * @param string $type "file" or "directory"
     * @param array<callable> $filterCallbacks
     * @param string $sort One of "name"/"file" (default), "fileext", "size", "tstamp", "crdate"; any other
     *                     value (including "" and "rw" - all items have the same permissions) sorts by name.
     *
     * @return array<string> identifiers
     */
    private function listItems(
        string $folderIdentifier,
        string $type,
        int $start,
        int $numberOfItems,
        bool $recursive,
        array $filterCallbacks,
        string $sort,
        bool $sortRev
    ): array {
        $folderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($folderIdentifier);

        $paths = [];
        foreach ($this->getDescendantPathsOrFail($folderIdentifier, $recursive) as $path => $pathType) {
            if ($type !== $pathType || $path === $folderIdentifier) {
                continue;
            }
            $entryName = \trim(\basename($path), '/');
            $entryFolderIdentifier = $this->getParentFolderIdentifierOfIdentifier($path);
            foreach ($filterCallbacks as $filterCallback) {
                if (-1 === $filterCallback($entryName, $path, $entryFolderIdentifier, [], $this)) {
                    continue 2;
                }
            }

            $paths[] = $path;
        }

        $paths = $this->sortPaths($folderIdentifier, $recursive, $paths, $type, $sort);
        if ($sortRev) {
            $paths = \array_reverse($paths);
        }

        return \array_slice($paths, \max(0, $start), $numberOfItems > 0 ? $numberOfItems : null);
    }

    /**
     * Sorts naturally and case-insensitively by the requested property (like TYPO3's LocalDriver),
     * with the item name and then the identifier as tie-breakers, so the order is deterministic.
     *
     * @param array<string> $paths
     *
     * @return array<string>
     */
    private function sortPaths(string $folderIdentifier, bool $recursive, array $paths, string $type, string $sort): array
    {
        $serverProperty = ['size' => 'size', 'tstamp' => 'mtime', 'crdate' => 'ctime'][$sort] ?? null;

        // Fetch the properties of all items with a single request, but only if needed for sorting.
        $properties = [];
        if (null !== $serverProperty && [] !== $paths) {
            $properties = $this->webdavClient->getDescendantProperties($folderIdentifier, $recursive) ?? [];
        }

        $sortingKeys = [];
        foreach ($paths as $path) {
            $name = \trim(\basename($path), '/');
            if (null !== $serverProperty) {
                // Like LocalDriver, folders have size 0.
                $sortingKeys[$path] = 'size' === $serverProperty && 'directory' === $type
                    ? 0
                    : (int)($properties[$path][$serverProperty] ?? 0);
            } elseif ('fileext' === $sort) {
                $sortingKeys[$path] = PathUtility::pathinfo($name, \PATHINFO_EXTENSION);
            } else {
                $sortingKeys[$path] = $name;
            }
        }

        \usort(
            $paths,
            static function (string $a, string $b) use ($sortingKeys): int {
                $keyA = $sortingKeys[$a];
                $keyB = $sortingKeys[$b];
                $result = \is_int($keyA) && \is_int($keyB)
                    ? $keyA <=> $keyB
                    : \strnatcasecmp((string)$keyA, (string)$keyB);
                if (0 === $result) {
                    $result = \strnatcasecmp(\trim(\basename($a), '/'), \trim(\basename($b), '/'));
                }
                return 0 !== $result ? $result : \strcmp($a, $b);
            }
        );

        return $paths;
    }

    /**
     * Closes a file handle that was passed to the WebDAV client for uploading. The PSR-7 stream
     * wrapping it owns the handle from then on, and some implementations (e.g. Guzzle's) close
     * it themselves when the stream is destroyed.
     *
     * @param resource $fileHandle
     */
    private function closeIfStillOpen($fileHandle): bool
    {
        if (!\is_resource($fileHandle)) {
            return true;
        }
        return \fclose($fileHandle);
    }

    /**
     * @return array<string, string>
     *
     * @throws \InvalidArgumentException if the folder cannot be listed, like TYPO3's LocalDriver does.
     */
    private function getDescendantPathsOrFail(string $folderIdentifier, bool $recursive): array
    {
        $paths = $this->webdavClient->getDescendantPaths($folderIdentifier, $recursive);
        if (null === $paths) {
            throw new \InvalidArgumentException(
                \sprintf('Cannot list items in directory %s - does not exist or is no directory', $folderIdentifier),
                1795427385
            );
        }
        return $paths;
    }

    private function getFileIdentifierFromParentFolderAndFileName(
        string $parentFolderIdentifier,
        string $filename
    ): string {
        $parentFolderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($parentFolderIdentifier);
        $newFileIdentifier = \rtrim($parentFolderIdentifier, '/') . '/' . $filename;
        return $this->canonicalizeAndCheckFileIdentifier($newFileIdentifier);
    }

    private function getFolderIdentifierFromParentFolderAndFolderName(
        string $parentFolderIdentifier,
        string $folderName
    ): string {
        $parentFolderIdentifier = $this->canonicalizeAndCheckFolderIdentifier($parentFolderIdentifier);
        $newFolderIdentifier = \rtrim($parentFolderIdentifier, '/') . '/' . \trim($folderName, '/') . '/';
        return $this->canonicalizeAndCheckFolderIdentifier($newFolderIdentifier);
    }

    /**
     * Creates a new temporary file and returns the path to it. Adds it to the list of files to be
     * deleted when the driver is destructed.
     *
     * @throws FileOperationErrorException
     */
    private function getTemporaryFileName(string $fileIdentifier): string
    {
        $temporaryFileName = \tempnam(\sys_get_temp_dir(), 'typo3_fal_webdav');
        if (false === $temporaryFileName) {
            throw new FileOperationErrorException(
                'Could not create temporary file in WebDAV FAL driver.',
                1643140437
            );
        }

        // Add file extension, otherwise the file will not be processed because the extension
        // is not in the list of whitelisted extensions.
        $newTemporaryFilename = $temporaryFileName . '.' . \pathinfo($fileIdentifier, \PATHINFO_EXTENSION);
        if (\file_exists($newTemporaryFilename)) {
            throw new FileOperationErrorException(
                'Could not rename temporary file in WebDAV FAL driver to contain the correct extension, '
                . 'because a file with the correct extension already exists.',
                1643140446
            );
        }
        $renameResult = \rename($temporaryFileName, $newTemporaryFilename);
        if (false === $renameResult) {
            throw new FileOperationErrorException(
                'Could not rename temporary file in WebDAV FAL driver to contain the correct extension.',
                1643140455
            );
        }

        $this->tempfileNames[] = $newTemporaryFilename;

        return $newTemporaryFilename;
    }

    /**
     * Extracts information about a file from the filesystem.
     *
     * @param string[] $propertiesToExtract array of properties which should be returned, if empty all will be extracted
     *
     * @throws ResourceDoesNotExistException
     * @throws FileOperationErrorException
     */
    private function extractFileInformation(string $identifier, array $propertiesToExtract = []): array
    {
        $identifier = $this->canonicalizeAndCheckFileIdentifier($identifier);

        if (empty($propertiesToExtract)) {
            $propertiesToExtract = [
                'size', 'mtime', 'ctime', 'mimetype', 'name',
                'extension', 'identifier', 'identifier_hash', 'storage', 'folder_hash',
            ];
        }

        $onlineProperties = [];
        // Only load online properties if one of them is needed.
        if ([] !== \array_intersect($propertiesToExtract, ['size', 'mtime', 'ctime', 'mimetype'])) {
            $onlineProperties = $this->webdavClient->getProperties($identifier);
        }

        $fileInformation = [];
        foreach ($propertiesToExtract as $property) {
            $fileInformation[$property] = $this->getSpecificFileInformation($identifier, $onlineProperties, $property);
        }
        $this->logger->debug(
            'Got file information',
            [
                'fileIdentifier' => $identifier,
                'fileInformation' => $fileInformation,
            ]
        );
        return $fileInformation;
    }

    /**
     * Extracts a specific FileInformation from the FileSystems.
     *
     * @throws FileOperationErrorException
     */
    private function getSpecificFileInformation(string $identifier, array $onlineProperties, string $property): int|string
    {
        if (\array_key_exists($property, $onlineProperties)) {
            return $onlineProperties[$property];
        }

        return match ($property) {
            'name' => \basename($identifier),
            'extension' => PathUtility::pathinfo($identifier, \PATHINFO_EXTENSION),
            'identifier' => $identifier,
            'storage' => $this->storageUid,
            'identifier_hash' => $this->hashIdentifier($identifier),
            'folder_hash' => $this->hashIdentifier($this->getParentFolderIdentifierOfIdentifier($identifier)),
            default => throw new \InvalidArgumentException(
                \sprintf('The information "%s" is not available for files from the webdav storage.', $property),
                1643142896
            ),
        };
    }
}
