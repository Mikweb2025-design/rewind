<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Files_Versions\Versions\IVersionManager;
use OCA\Rewind\Domain\LineDiff;
use OCA\Rewind\Domain\Snapshot;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * "Then vs now": what one file looked like at the chosen moment and what it looks like now. Text is diffed line by line,
 * images are shown side by side, everything else is compared by fingerprint (size, entropy, file signature). Read only.
 */
class CompareService {
	public function __construct(private RewindService $rewind, private IRootFolder $root, private LoggerInterface $logger) {
	}

	/**
	 * @param string $type step type of the preview (rollback, restore, trash, rename) or '' for "any file"
	 * @return array{path:string,ts:int,type:string,then:?array,now:?array,verdict:string,diff:?array}
	 */
	public function compare(string $uid, string $type, string $path, int $ts, ?int $fileId, ?int $deleted, ?string $to): array {
		$user = $this->rewind->user($uid);
		$uf = $this->root->getUserFolder($uid);
		$then = null;
		$now = null;
		$thenText = null;
		$nowText = null;
		$current = $this->rewind->node($uf, $fileId, $path);
		if ($current !== null && !$current instanceof File) {
			$current = null;
		}
		switch ($type) {
			case 'restore':
				$item = $this->rewind->trashFor($this->rewind->trashItems($user), $path, $deleted ?? $ts);
				if ($item !== null) {
					try {
						$node = $this->root->get('/' . $uid . '/files_trashbin/files' . $item->getTrashPath());
						if ($node instanceof File) {
							[$then, $thenText] = $this->side(basename($path), $node->getMimetype(), $node->getSize(), $item->getDeletedTime(), fn () => $node->fopen('r'), 'trash');
						}
					} catch (\Throwable $e) {
						$then = $this->missing(basename($path), 'trash');
					}
				}
				$now = null;
				break;
			case 'trash':
				$then = null;
				if ($current !== null) {
					[$now, $nowText] = $this->current($current);
				}
				break;
			case 'rename':
				if ($current !== null) {
					[$now, $nowText] = $this->current($current);
					$then = ['name' => basename((string)$to)] + $now;
					$thenText = $nowText;
				}
				break;
			default:
				if ($current !== null) {
					[$now, $nowText] = $this->current($current);
					$v = $this->rewind->version($user, $current, $ts);
					if ($v !== null && $v->getTimestamp() < $current->getMTime()) {
						$vm = \OC::$server->get(IVersionManager::class);
						[$then, $thenText] = $this->side(basename($path), (string)$v->getMimeType(), (int)$v->getSize(), (int)$v->getTimestamp(), fn () => $vm->read($v), 'version');
					} elseif ($type === '' || $v !== null) {
						// no older version: the file did not change since then
						[$then, $thenText] = [['source' => 'current'] + $now, $nowText];
					}
				}
		}
		$diff = null;
		if ($thenText !== null && $nowText !== null) {
			$diff = LineDiff::hunks(LineDiff::diff(LineDiff::lines($thenText), LineDiff::lines($nowText)));
		} elseif ($thenText !== null && $now === null) {
			$diff = LineDiff::hunks(LineDiff::diff(LineDiff::lines($thenText), []));
		} elseif ($nowText !== null && $then === null) {
			$diff = LineDiff::hunks(LineDiff::diff([], LineDiff::lines($nowText)));
		}
		$verdict = $type === 'rename' ? 'renamed' : Snapshot::verdict($then, $now);
		return ['path' => $path, 'to' => $to, 'ts' => $ts, 'type' => $type, 'then' => $then, 'now' => $now, 'verdict' => $verdict, 'diff' => $diff];
	}

	private function current(File $f): array {
		return $this->side($f->getName(), $f->getMimetype(), $f->getSize(), $f->getMTime(), fn () => $f->fopen('r'), 'current');
	}

	private function missing(string $name, string $source): array {
		return ['name' => $name, 'source' => $source, 'size' => null, 'mtime' => null, 'kind' => 'binary', 'entropy' => null, 'magic' => null, 'encrypted' => false, 'hash' => null, 'image' => null, 'error' => 'unreadable'];
	}

	/** @return array{0:array,1:?string} side + its text when it is text */
	private function side(string $name, string $mime, int|float $size, int $mtime, callable $open, string $source): array {
		$bytes = '';
		$complete = false;
		try {
			$h = $open();
			if (!is_resource($h)) {
				return [$this->missing($name, $source), null];
			}
			$limit = max(Snapshot::TEXT_MAX, Snapshot::IMAGE_MAX) + 1;
			while (!feof($h) && strlen($bytes) < $limit) {
				$chunk = fread($h, 65536);
				if ($chunk === false || $chunk === '') {
					break;
				}
				$bytes .= $chunk;
			}
			$complete = feof($h) || strlen($bytes) < $limit;
			fclose($h);
		} catch (\Throwable $e) {
			$this->logger->info('Rewind compare: cannot read ' . $name . ': ' . $e->getMessage(), ['app' => 'rewind']);
			return [$this->missing($name, $source), null];
		}
		$fp = Snapshot::fingerprint($name, $bytes);
		$kind = Snapshot::kind($name, $mime, substr($bytes, 0, 8192));
		$text = null;
		$image = null;
		if ($kind === 'text' && strlen($bytes) <= Snapshot::TEXT_MAX && Snapshot::isText($bytes)) {
			$text = $bytes;
		} elseif ($kind === 'text') {
			$kind = 'binary';
		}
		if ($kind === 'image' && $complete && strlen($bytes) <= Snapshot::IMAGE_MAX) {
			$image = 'data:' . Snapshot::IMAGE_EXT[Snapshot::ext($name)] . ';base64,' . base64_encode($bytes);
		}
		return [['name' => $name, 'source' => $source, 'size' => (int)$size, 'mtime' => $mtime, 'mime' => $mime, 'kind' => $kind] + $fp
			+ ['hash' => $complete ? sha1($bytes) : null, 'image' => $image, 'head' => bin2hex(substr($bytes, 0, 256)), 'error' => null], $text];
	}
}
