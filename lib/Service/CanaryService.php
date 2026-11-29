<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Rewind\Domain\Canary;
use OCA\Rewind\Storage\FreezeWrapper;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/** Places the decoy files (see Domain\Canary) and puts back missing ones. */
class CanaryService {
	/** true while Rewind itself writes a decoy: those file events are not journaled and never trip the shield */
	public static bool $placing = false;

	public function __construct(
		private Config $config,
		private IRootFolder $root,
		private IUserManager $users,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}

	public function enabled(): bool {
		return (bool)$this->config->get('enabled') && (bool)$this->config->get('canary');
	}

	/** place the missing decoys of one account; returns how many were created */
	public function ensure(string $uid): int {
		if (!$this->enabled() || in_array($uid, (array)$this->config->get('excluded_users'), true)) {
			return 0;
		}
		$made = 0;
		[$placing, $bypass] = [self::$placing, FreezeWrapper::$bypass];
		self::$placing = true;
		FreezeWrapper::$bypass = true;
		try {
			foreach ($this->folders($uid) as $dir) {
				foreach (Canary::NAMES as $name) {
					$data = $this->content($name);
					if ($data === null) {
						continue;
					}
					// write only when missing or different: rewriting an identical decoy on every status request would churn versions
					$exists = $dir->nodeExists($name);
					if ($exists) {
						$node = $dir->get($name);
						if ($node instanceof File && $node->getContent() === $data) {
							continue;
						}
					}
					$this->write($dir, $name, $data);
					$made++;
				}
			}
		} catch (\Throwable $e) {
			$this->logger->info('Rewind could not place decoy files for ' . $uid . ': ' . $e->getMessage(), ['app' => 'rewind']);
		} finally {
			self::$placing = $placing;
			FreezeWrapper::$bypass = $bypass;
		}
		return $made;
	}

	/**
	 * Write a decoy straight into the storage and update the file cache. Going below the view (no file hooks) keeps the
	 * placing out of the Activity stream, the Rewind journal and the versions of the user: it is not a change the user made.
	 * Storage wrappers (encryption, quota) still apply.
	 */
	private function write(Folder $dir, string $name, string $data): void {
		$storage = $dir->getStorage();
		$internal = ltrim($dir->getInternalPath() . '/' . $name, '/');
		if ($storage->file_put_contents($internal, $data) === false) {
			throw new \RuntimeException('cannot write ' . $internal);
		}
		$storage->getUpdater()->update($internal);
	}

	/** existing decoys of one account, relative paths */
	public function list(string $uid): array {
		$out = [];
		try {
			$uf = $this->root->getUserFolder($uid);
			foreach ($this->folders($uid) as $dir) {
				$rel = rtrim(substr($dir->getPath(), strlen($uf->getPath())), '/');
				foreach (Canary::NAMES as $name) {
					if ($dir->nodeExists($name)) {
						$out[] = $rel . '/' . $name;
					}
				}
			}
		} catch (\Throwable) {
		}
		return $out;
	}

	/** background job: every account that has logged in at least once */
	public function ensureAll(): array {
		$stats = ['ts' => time(), 'users' => 0, 'created' => 0];
		if (!$this->enabled()) {
			return $stats;
		}
		$this->users->callForSeenUsers(function (IUser $u) use (&$stats): void {
			if (!$u->isEnabled()) {
				return;
			}
			$stats['users']++;
			$stats['created'] += $this->ensure($u->getUID());
		});
		$this->appConfig->setValueString('rewind', 'canary_stats', (string)json_encode($stats));
		return $stats;
	}

	public function stats(): array {
		$s = json_decode($this->appConfig->getValueString('rewind', 'canary_stats', ''), true);
		return is_array($s) ? $s : [];
	}

	/** the folders that get decoys: the account root and the configured top-level folders on the same storage (no shares, no external mounts) */
	private function folders(string $uid): array {
		$uf = $this->root->getUserFolder($uid);
		$mount = $uf->getMountPoint()->getMountPoint();
		$out = [];
		$locations = Canary::locations((array)$this->config->get('canary_folders'), function (string $f) use ($uf, $mount): bool {
			try {
				$n = $uf->get($f);
				return $n instanceof Folder && $n->getMountPoint()->getMountPoint() === $mount && $n->isCreatable();
			} catch (\Throwable) {
				// only folders the user has: Rewind never creates folders in an account
				return false;
			}
		});
		foreach ($locations as $loc) {
			$out[] = $loc === '/' ? $uf : $uf->get(ltrim($loc, '/'));
		}
		return array_values(array_filter($out, fn (Folder $f) => $f->isCreatable()));
	}

	private const TEXT = 'Rewind tripwire. This file protects your files against ransomware: if a program changes, renames, deletes or encrypts it, '
		. 'Rewind treats that as an attack and freezes the device. You can open it, but please do not edit, rename, move or delete it.';

	/** real documents (correct structure and magic bytes) so ransomware that picks files by type takes them */
	public function content(string $name): ?string {
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return match ($ext) {
			'pdf' => self::pdf(self::TEXT),
			'docx' => self::docx(self::TEXT),
			default => self::TEXT . "\n",
		};
	}

	public static function pdf(string $text): string {
		$lines = array_map(fn ($l) => '(' . strtr($l, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ') Tj T*', explode("\n", wordwrap($text, 80, "\n", true)));
		$stream = "BT /F1 11 Tf 14 TL 50 790 Td\n" . implode("\n", $lines) . "\nET";
		$objs = [
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
			'<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream",
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
		];
		$out = "%PDF-1.4\n";
		$offsets = [];
		foreach ($objs as $i => $o) {
			$offsets[] = strlen($out);
			$out .= ($i + 1) . " 0 obj\n" . $o . "\nendobj\n";
		}
		$xref = strlen($out);
		$out .= 'xref' . "\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
		foreach ($offsets as $off) {
			$out .= sprintf("%010d 00000 n \n", $off);
		}
		return $out . 'trailer << /Size ' . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
	}

	public static function docx(string $text): ?string {
		if (!class_exists(\ZipArchive::class)) {
			return null;
		}
		$tmp = tempnam(sys_get_temp_dir(), 'rwc');
		if ($tmp === false) {
			return null;
		}
		$z = new \ZipArchive();
		if ($z->open($tmp, \ZipArchive::OVERWRITE) !== true) {
			@unlink($tmp);
			return null;
		}
		// fixed entry timestamps: the decoy bytes must never change, or every check would look like an edit
		$mt = 315532800; // 1980-01-01, the earliest a zip can store
		$z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
		$z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
		$z->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'
			. htmlspecialchars($text, ENT_XML1) . '</w:t></w:r></w:p></w:body></w:document>');
		foreach (['[Content_Types].xml', '_rels/.rels', 'word/document.xml'] as $entry) {
			$z->setMtimeName($entry, $mt);
		}
		$z->close();
		$data = (string)file_get_contents($tmp);
		@unlink($tmp);
		return $data === '' ? null : $data;
	}
}
