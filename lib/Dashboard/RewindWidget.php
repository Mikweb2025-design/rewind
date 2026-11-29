<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Dashboard;

use OCA\Rewind\AppInfo\Application;
use OCA\Rewind\Service\Config;
use OCA\Rewind\Service\FreezeService;
use OCA\Rewind\Service\IncidentService;
use OCA\Rewind\Service\RewindService;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Util;

/** Dashboard: shield status, last incident, last rewind. The web dashboard uses js/rw-dashboard.js, the API (mobile apps) getItems(). */
class RewindWidget implements IAPIWidget, IIconWidget, IButtonWidget {
	private const T = [
		'en' => ['ok' => 'Shield: protected', 'off' => 'Shield: off', 'frozen' => 'Shield: frozen to keep your files safe', 'alert' => 'Shield: suspicious activity',
			'incident' => 'Last incident', 'none' => 'No incidents', 'rewind' => 'Last rewind', 'open' => 'Open Rewind', 'score' => 'score'],
		'de' => ['ok' => 'Schutzschild: geschützt', 'off' => 'Schutzschild: aus', 'frozen' => 'Schutzschild: eingefroren, damit deine Dateien sicher bleiben', 'alert' => 'Schutzschild: verdächtige Aktivität',
			'incident' => 'Letzter Vorfall', 'none' => 'Keine Vorfälle', 'rewind' => 'Letztes Zurückspulen', 'open' => 'Rewind öffnen', 'score' => 'Wert'],
		'it' => ['ok' => 'Scudo: protetto', 'off' => 'Scudo: spento', 'frozen' => 'Scudo: bloccato per tenere al sicuro i tuoi file', 'alert' => 'Scudo: attività sospetta',
			'incident' => 'Ultimo incidente', 'none' => 'Nessun incidente', 'rewind' => 'Ultimo riavvolgimento', 'open' => 'Apri Rewind', 'score' => 'punteggio'],
	];

	public function __construct(private IURLGenerator $urls, private IFactory $l10n, private Config $config, private FreezeService $freeze,
		private IncidentService $incidents, private RewindService $rewind, private IConfig $sys) {
	}

	public function getId(): string {
		return Application::APP_ID;
	}

	public function getTitle(): string {
		return 'Rewind';
	}

	public function getOrder(): int {
		return 30;
	}

	public function getIconClass(): string {
		return 'icon-rewind-widget';
	}

	public function getIconUrl(): string {
		return $this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg'));
	}

	public function getUrl(): ?string {
		return $this->urls->linkToRouteAbsolute('rewind.page.index');
	}

	public function load(): void {
		Util::addScript(Application::APP_ID, 'rw-i18n');
		Util::addScript(Application::APP_ID, 'rw-dashboard');
		Util::addStyle(Application::APP_ID, 'rw-extra');
	}

	public function getWidgetButtons(string $userId): array {
		return [new WidgetButton(WidgetButton::TYPE_MORE, (string)$this->getUrl(), $this->t($userId, 'open'))];
	}

	/** @return list<WidgetItem> */
	public function getItems(string $userId, ?string $since = null, int $limit = 7): array {
		$app = (string)$this->getUrl();
		$icon = $this->getIconUrl();
		$open = array_values(array_filter($this->incidents->list($userId, 5), fn ($i) => in_array($i['status'], ['open', 'frozen'], true)));
		$state = !$this->config->get('enabled') ? 'off' : ($this->freeze->active($userId) !== [] ? 'frozen' : ($open !== [] ? 'alert' : 'ok'));
		$items = [new WidgetItem($this->t($userId, $state), (string)$this->config->get('mode'), $app, $icon, 'shield')];
		$last = $this->incidents->list($userId, 1)[0] ?? null;
		$items[] = $last === null
			? new WidgetItem($this->t($userId, 'none'), '', $app, $icon, 'incident')
			: new WidgetItem($this->t($userId, 'incident') . ': ' . date('Y-m-d H:i', $last['started']), $this->t($userId, 'score') . ' ' . $last['score'] . '/100 · ' . $last['status'], $app . '#incident/' . $last['id'], $icon, 'incident-' . $last['id']);
		$op = $this->rewind->operations($userId, 1)[0] ?? null;
		if ($op !== null) {
			$items[] = new WidgetItem($this->t($userId, 'rewind') . ': ' . ($op['folder'] === '/' ? '/' : $op['folder']), date('Y-m-d H:i', $op['created']) . ' → ' . date('Y-m-d H:i', $op['target']) . ' · ' . $op['status'], $app, $icon, 'op-' . $op['id']);
		}
		return array_slice($items, 0, max(1, $limit));
	}

	private function t(string $uid, string $key): string {
		$lang = substr((string)$this->sys->getUserValue($uid, 'core', 'lang', $this->l10n->findLanguage()), 0, 2);
		return (self::T[$lang] ?? self::T['en'])[$key];
	}
}
