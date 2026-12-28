<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mail;

use OCA\Faktura\Exception\ValidationException;
use OCP\Files\File;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ISharedStorage;
use OCP\IRequest;
use OCP\Lock\LockedException;

/**
 * Files a user adds to an e-mail next to the document, e.g. a timesheet: from
 * their Nextcloud files ("paths") or uploaded with the request ("files").
 * They are only sent, not stored; the audit log keeps name and checksum.
 */
class ExtraAttachments {
	public const MAX_FILES = 10;
	/** Many mail servers refuse e-mails above 20 to 25 MB, and base64 adds a third */
	public const MAX_BYTES = 15 * 1024 * 1024;
	private const TOO_LARGE = 'The added files are too large together (at most 15 MB)';

	public function __construct(
		private IRootFolder $rootFolder,
		private IMimeTypeDetector $mimeTypes,
	) {
	}

	/**
	 * @return list<array{name: string, content: string, mime: string}>
	 * @throws ValidationException field "files"
	 */
	public function fromRequest(string $userId, IRequest $request): array {
		if (str_starts_with($request->getHeader('Content-Type'), 'multipart/form-data') && $request->getParam('body') === null) {
			// PHP drops the whole form when it is larger than post_max_size
			throw new ValidationException(['files' => 'The file did not arrive. It may be too large.']);
		}
		$uploads = self::uploads($request->getUploadedFile('files'));
		$paths = $request->getParam('paths', []);
		$paths = is_array($paths) ? array_values(array_filter($paths, 'is_string')) : [];
		if (count($uploads) + count($paths) > self::MAX_FILES) {
			throw new ValidationException(['files' => sprintf('At most %d files', self::MAX_FILES)]);
		}
		$bytes = array_sum(array_column($uploads, 'size'));
		if ($bytes > self::MAX_BYTES) {
			throw new ValidationException(['files' => self::TOO_LARGE]);
		}
		$list = $this->fromFiles($userId, $paths, self::MAX_BYTES - $bytes);
		foreach ($uploads as $upload) {
			$name = self::name($upload['name']);
			$list[] = ['name' => $name, 'content' => (string)file_get_contents($upload['tmp_name']), 'mime' => $this->mimeTypes->detectPath($name)];
		}
		return $list;
	}

	/**
	 * @param list<string> $paths relative to the user's files
	 * @return list<array{name: string, content: string, mime: string}>
	 * @throws ValidationException field "files"
	 */
	public function fromFiles(string $userId, array $paths, int $maxBytes = self::MAX_BYTES): array {
		$list = [];
		$bytes = 0;
		foreach ($paths as $path) {
			try {
				$file = $this->rootFolder->getUserFolder($userId)->get($path);
				if (!$file instanceof File) {
					throw new ValidationException(['files' => 'Not a file']);
				}
				if (!self::mayLeave($file)) {
					throw new ValidationException(['files' => 'This file was shared without permission to download: ' . $file->getName()]);
				}
				$bytes += $file->getSize();
				if ($bytes > $maxBytes) {
					throw new ValidationException(['files' => self::TOO_LARGE]);
				}
				$list[] = ['name' => self::name($file->getName()), 'content' => $file->getContent(), 'mime' => $file->getMimeType()];
			} catch (NotFoundException|NotPermittedException|LockedException) {
				throw new ValidationException(['files' => 'This file cannot be read: ' . basename($path)]);
			}
		}
		return $list;
	}

	/**
	 * Appends the files; one with the name of another gets a number, because
	 * some mail programs show or save only one of them.
	 *
	 * @param list<array{name: string, content: string, mime: string}> $attachments
	 * @param list<array{name: string, content: string, mime: string}> $extra
	 * @return list<array{name: string, content: string, mime: string}>
	 */
	public static function append(array $attachments, array $extra): array {
		foreach ($extra as $file) {
			$used = array_map(static fn (array $a): string => mb_strtolower($a['name']), $attachments);
			$dot = strrpos($file['name'], '.');
			[$base, $extension] = $dot > 0 ? [substr($file['name'], 0, $dot), substr($file['name'], $dot)] : [$file['name'], ''];
			for ($n = 2; in_array(mb_strtolower($file['name']), $used, true); $n++) {
				$file['name'] = sprintf('%s (%d)%s', $base, $n, $extension);
			}
			$attachments[] = $file;
		}
		return $attachments;
	}

	/** Files shared "view only" must not get out this way either. */
	private static function mayLeave(File $file): bool {
		$storage = $file->getStorage();
		if (!$storage->instanceOfStorage(ISharedStorage::class)) {
			return true;
		}
		/** @var ISharedStorage $storage */
		return $storage->getShare()->getAttributes()?->getAttribute('permissions', 'download') !== false;
	}

	private static function name(string $name): string {
		$name = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', basename(str_replace('\\', '/', $name))));
		return $name !== '' ? $name : 'file';
	}

	/**
	 * Entry of $_FILES for "files[]".
	 *
	 * @return list<array{name: string, tmp_name: string, size: int}>
	 */
	private static function uploads(mixed $entry): array {
		if (!is_array($entry) || !is_array($entry['tmp_name'] ?? null)) {
			return [];
		}
		$list = [];
		foreach ($entry['tmp_name'] as $i => $tmp) {
			if (($entry['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) {
				throw new ValidationException(['files' => 'The file did not arrive. It may be too large.']);
			}
			$list[] = ['name' => (string)($entry['name'][$i] ?? ''), 'tmp_name' => $tmp, 'size' => (int)filesize($tmp)];
		}
		return $list;
	}
}
