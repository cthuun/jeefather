<?php
/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Plugin Jeefather : client de l'API cloud Grainfather
* (community.grainfather.com/api, API non officielle reverse-engineeree).
* Le parsing des reponses est delegue a jeefatherParser (classe pure, testable).
*/

require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
require_once dirname(__FILE__) . '/jeefather_parser.class.php';

class jeefather extends eqLogic
{
	/* Derniere erreur de login (bouton "Tester le login").
	 * Stockage en config : une propriete publique dans une classe eqLogic
	 * serait serialisee par le save() de Jeedom et casserait l'INSERT SQL. */
	private static function setLastLoginError(string $err): void
	{
		config::save('jeefather::lastLoginError', $err, 'jeefather');
	}
	public static function getLastLoginError(): string
	{
		return (string) config::byKey('jeefather::lastLoginError', 'jeefather', '');
	}

	/* ---------------------------------------------------------------------
	 * Client API cloud Grainfather
	 * ------------------------------------------------------------------- */

	public static function apiBase(): string
	{
		return 'https://community.grainfather.com/api';
	}

	/**
	 * Appel authentifie a l'API cloud. Gere le login et le re-login sur 401.
	 * @param string $path  ex: '/equipment/fermentation-devices'
	 * @param string $method GET|POST|PUT|DELETE
	 * @param array|null $body payload JSON
	 * @param bool $retry   autorise un re-login sur 401
	 * @return array tableau decode, ou ['error' => message, 'http' => code]
	 */
	public static function apiCall(string $path, string $method = 'GET', ?array $body = null, bool $retry = true): array
	{
		$token = self::getToken();
		if ($token === null) {
			return ['error' => 'Authentification impossible (pas de token)'];
		}

		$headers = [
			'Authorization: Bearer ' . $token,
			'Accept: application/json',
			'Content-Type: application/json',
		];
		// Retry sur erreur de transport (timeout, DNS) : le cloud Grainfather
		// a des episodes de latence recurrents. 3 tentatives, backoff 2s puis 5s.
		$maxAttempts = 3;
		$response = false;
		$httpCode = 0;
		$curlErr = '';
		for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
			$ch = curl_init();
			curl_setopt_array($ch, [
				CURLOPT_URL => self::apiBase() . $path,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT => 20,
				CURLOPT_CONNECTTIMEOUT => 10,
				CURLOPT_CUSTOMREQUEST => strtoupper($method),
				CURLOPT_HTTPHEADER => $headers,
			]);
			if ($body !== null) {
				curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
			}
			$response = curl_exec($ch);
			$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$curlErr = curl_error($ch);
			curl_close($ch);

			log::add('jeefather', 'debug', 'API ' . strtoupper($method) . ' ' . $path . ' (tentative ' . $attempt . '/' . $maxAttempts . ') -> HTTP ' . $httpCode . ($curlErr !== '' ? ' (' . $curlErr . ')' : ''));

			if ($response !== false) {
				break;
			}
			if ($attempt < $maxAttempts) {
				$wait = $attempt === 1 ? 2 : 5;
				log::add('jeefather', 'debug', 'Nouvelle tentative sur ' . $path . ' dans ' . $wait . 's');
				sleep($wait);
			}
		}

		if ($response === false) {
			log::add('jeefather', 'error', 'Erreur curl sur ' . $path . ' apres ' . $maxAttempts . ' tentatives : ' . $curlErr);
			return ['error' => $curlErr, 'http' => 0];
		}

		$data = json_decode($response, true);
		if (!is_array($data)) {
			$data = ['raw' => $response];
		}

		if ($httpCode === 401 && $retry) {
			log::add('jeefather', 'debug', 'Token expire (401), re-login...');
			config::save('jeefather::token', '', 'jeefather');
			config::save('jeefather::tokenDate', 0, 'jeefather');
			if (self::login()) {
				return self::apiCall($path, $method, $body, false);
			}
			return ['error' => 'Re-authentification echouee', 'http' => 401];
		}

		if ($httpCode >= 400 || (isset($data['success']) && $data['success'] === false)) {
			log::add('jeefather', 'warning', 'API ' . $path . ' HTTP ' . $httpCode . ' : ' . substr($response, 0, 300));
			$data['error'] = $data['error'] ?? $data['errorMsg'] ?? ('HTTP ' . $httpCode);
			$data['http'] = $httpCode;
		}
		return $data;
	}

	/**
	 * Retourne un token valide (cache en config, TTL 50 min) ou null.
	 */
	public static function getToken(): ?string
	{
		$token = config::byKey('jeefather::token', 'jeefather');
		$date = (int) config::byKey('jeefather::tokenDate', 'jeefather', 0);
		if ($token === '' || $token === null) {
			return self::login() ? config::byKey('jeefather::token', 'jeefather') : null;
		}
		if ($date > 0 && (time() - $date) > 50 * 60) {
			return self::login() ? config::byKey('jeefather::token', 'jeefather') : null;
		}
		return $token;
	}

	/**
	 * POST /auth/login avec email + password du compte Grainfather.
	 */
	public static function login(): bool
	{
		$email = config::byKey('jeefather::email', 'jeefather');
		$password = config::byKey('jeefather::password', 'jeefather');
		if ($email === '' || $password === '') {
			log::add('jeefather', 'warning', 'Identifiants cloud Grainfather non configures');
			return false;
		}

		$ch = curl_init();
		curl_setopt_array($ch, [
			CURLOPT_URL => self::apiBase() . '/auth/login',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 20,
			CURLOPT_POST => true,
			CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
			CURLOPT_POSTFIELDS => json_encode(['email' => $email, 'password' => $password]),
		]);
		$response = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($response === false) {
			self::setLastLoginError('curl: ' . $httpCode);
			log::add('jeefather', 'error', 'Login Grainfather echoue (curl)');
			return false;
		}
		$data = json_decode($response, true);
		// l'API renvoie HTTP 200 meme en cas d'echec : {"success":false,"errorMsg":"..."}
		if (is_array($data) && isset($data['success']) && $data['success'] === false) {
			self::setLastLoginError((string) ($data['errorMsg'] ?? $data['error'] ?? 'credentials'));
			log::add('jeefather', 'error', 'Login Grainfather refuse: ' . self::getLastLoginError());
			return false;
		}
		if ($httpCode !== 200) {
			self::setLastLoginError('HTTP ' . $httpCode);
			log::add('jeefather', 'error', 'Login Grainfather echoue (HTTP ' . $httpCode . ')');
			return false;
		}
		$token = is_array($data) ? jeefatherParser::extractToken($data) : null;
		if (!$token) {
			self::setLastLoginError('pas de token dans la reponse (cles: ' . (is_array($data) ? implode(',', array_keys($data)) : 'n/a') . ')');
			log::add('jeefather', 'error', 'Login OK mais aucun token dans la reponse');
			return false;
		}
		config::save('jeefather::token', $token, 'jeefather');
		config::save('jeefather::tokenDate', time(), 'jeefather');
		log::add('jeefather', 'debug', 'Login Grainfather reussi');
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Endpoints metier
	 * ------------------------------------------------------------------- */

	/** Liste normalisee des devices de fermentation (contrôleur WiFi, capteurs Pill...). */
	public static function getDevices(): array
	{
		$data = self::apiCall('/equipment/fermentation-devices');
		if (isset($data['error'])) {
			log::add('jeefather', 'warning', 'getDevices erreur API : ' . $data['error'] . ' (HTTP ' . ($data['http'] ?? '?') . ')');
			return [];
		}
		$out = [];
		foreach (jeefatherParser::extractDevices($data) as $d) {
			$out[] = jeefatherParser::extractDevice($d);
		}
		log::add('jeefather', 'debug', 'getDevices : ' . count($out) . ' device(s) recu(s) du cloud');
		return $out;
	}

	/** Liste normalisee (toutes pages) des brew sessions. */
	public static function getBrewSessions(): array
	{
		$sessions = [];
		$path = '/2/brew-sessions';
		$guard = 0;
		$pages = 0;
		while ($path !== null && $guard++ < 20) {
			$data = self::apiCall($path);
			if (isset($data['error'])) {
				log::add('jeefather', 'warning', 'getBrewSessions erreur API sur ' . $path . ' : ' . $data['error'] . ' (HTTP ' . ($data['http'] ?? '?') . ')');
				break;
			}
			$pages++;
			foreach (jeefatherParser::extractSessions($data) as $s) {
				$sessions[] = jeefatherParser::extractSession($s);
			}
			$path = jeefatherParser::nextPagePath($data['next_page_url'] ?? $data['nextPageUrl'] ?? null);
		}
		log::add('jeefather', 'debug', 'getBrewSessions : ' . count($sessions) . ' session(s) sur ' . $pages . ' page(s)');
		return $sessions;
	}

	/* ---------------------------------------------------------------------
	 * Option "panel" : etats de brassin masques (config jeefather::panelHide_<statut> = '1')
	 * ------------------------------------------------------------------- */

	/** Statuts de brassin masqués dans le panel (checkboxes de la configuration du plugin). */
	public static function hiddenPanelStatuses(): array
	{
		$hidden = [];
		foreach (jeefatherParser::PANEL_STATUSES as $st) {
			if ((string) config::byKey('jeefather::panelHide_' . $st, 'jeefather', '0') === '1') {
				$hidden[] = $st;
			}
		}
		return $hidden;
	}

	/** Statuts de brassin visibles dans le panel (tous par defaut). */
	public static function visiblePanelStatuses(): array
	{
		return jeefatherParser::visiblePanelStatuses(self::hiddenPanelStatuses());
	}

	/* ---------------------------------------------------------------------
	 * Cron declare dans plugin_info/info.json (schedule toutes les 5 min) :
	 * visible et lancable manuellement dans Analyse > Moteur de taches
	 * sous le nom jeefather::pullCron
	 * ------------------------------------------------------------------- */

	public static function pullCron(): void
	{
		$interval = (int) config::byKey('jeefather::pullInterval', 'jeefather', 5);
		if ($interval < 1) $interval = 5;

		// relie l'option "intervalle" au schedule reel du cron
		self::syncCronSchedule($interval);

		$last = (int) config::byKey('jeefather::lastPull', 'jeefather', 0);
		if ($last > 0 && (time() - $last) < ($interval * 60)) {
			log::add('jeefather', 'debug', 'pullCron ignore : dernier pull il y a ' . (time() - $last) . 's (intervalle ' . $interval . ' min)');
			return;
		}
		log::add('jeefather', 'info', 'pullCron demarre (dernier pull : ' . ($last > 0 ? date('Y-m-d H:i:s', $last) : 'jamais') . ', intervalle ' . $interval . ' min)');
		config::save('jeefather::lastPull', time(), 'jeefather');
		self::pullAll();
		log::add('jeefather', 'info', 'pullCron termine');
	}

	/** Synchro manuelle (bouton "Lancer la synchro" dans la configuration du plugin) : ignore l'intervalle du cron. */
	public static function pullNow(): void
	{
		log::add('jeefather', 'info', 'Synchro manuelle lancee depuis la configuration du plugin');
		config::save('jeefather::lastPull', time(), 'jeefather');
		self::pullAll();
		log::add('jeefather', 'info', 'Synchro manuelle terminee');
	}

	/** Cree ou met a jour le cron jeefather::pullCron avec un schedule aligne sur l'intervalle (minutes). */
	private static function syncCronSchedule(int $interval): void
	{
		$schedule = ($interval >= 60) ? '0 * * * *' : ('*/' . $interval . ' * * * *');
		$cron = cron::byClassAndFunction('jeefather', 'pullCron');
		if (!is_object($cron)) {
			$cron = new cron();
			$cron->setClass('jeefather');
			$cron->setFunction('pullCron');
			$cron->setEnable(1);
			if (method_exists($cron, 'setName')) { $cron->setName('Pull cloud Grainfather'); }
		}
		if ($cron->getSchedule() !== $schedule) {
			$cron->setSchedule($schedule);
			$cron->save();
			log::add('jeefather', 'debug', 'Schedule du cron pullCron mis a jour : ' . $schedule);
		}
	}

	/** Cache transient des sessions cloud pendant syncSessionEquipments (evite un appel API par save() via preSave). */
	private static ?array $syncSessionsCache = null;

	public static function pullAll(): void
	{
		// creation automatique d'un equipement par brew session : chaque valeur du panel
		// a alors une commande historisee (courbes dans Analyse -> Historique)
		$sessions = null;
		if ((string) config::byKey('jeefather::noAutoCreateSessions', 'jeefather', '0') !== '1') {
			$sessions = self::getBrewSessions();
			$created = self::syncSessionEquipments($sessions);
			if ($created > 0) {
				log::add('jeefather', 'info', 'pullAll : ' . $created . ' equipement(s) session cree(s) automatiquement');
			}
		}

		$eqs = self::byType('jeefather');
		$enabled = 0;
		foreach ($eqs as $eq) {
			if (!$eq->getIsEnable()) continue;
			if ($eq->getConfiguration('type', 'device') === 'global') continue; // mis a jour par syncGlobalEquipment
			$enabled++;
			log::add('jeefather', 'debug', 'pullAll : pull de ' . $eq->getName() . ' (id=' . $eq->getId() . ')');
			try {
				$eq->pull();
			} catch (Throwable $e) {
				log::add('jeefather', 'error', 'Pull ' . $eq->getName() . ' : ' . $e->getMessage());
			}
		}

		// numero de brassin (colonne # du panel), historise sur chaque equipement session
		if ($sessions === null) $sessions = self::getBrewSessions();
		self::updateBrewNumbers(jeefatherParser::assignBrewNumbers($sessions));
		// indicateur global : au moins une fermentation en cours, et combien
		self::syncGlobalEquipment($sessions);

		log::add('jeefather', 'info', 'pullAll : ' . count($eqs) . ' equipement(s) au total, ' . $enabled . ' actif(s) mis a jour');
	}

	/** Cree un equipement (type session) pour chaque brew session du cloud qui n'en a pas encore. */
	public static function syncSessionEquipments(array $sessions): int
	{
		$existing = [];
		foreach (self::byType('jeefather') as $eq) {
			if ($eq->getConfiguration('type', 'device') === 'session') {
				$existing[(string) $eq->getConfiguration('sessionId')] = true;
			}
		}
		self::$syncSessionsCache = $sessions;
		$created = 0;
		try {
			foreach ($sessions as $s) {
				$sid = (string) $s['id'];
				if ($sid === '' || isset($existing[$sid])) continue;
				$eq = new jeefather();
				$eq->setEqType_name('jeefather');
				$eq->setLogicalId('session_' . $sid);
				$eq->setConfiguration('type', 'session');
				$eq->setConfiguration('sessionId', $sid);
				$eq->setName(($s['name'] !== '' ? $s['name'] : 'Batch') . ' (#' . $sid . ')');
				$eq->setIsEnable(1);
				$eq->setIsVisible(1);
				$eq->save();
				$existing[$sid] = true;
				$created++;
			}
		} finally {
			self::$syncSessionsCache = null;
		}
		return $created;
	}

	/** Met a jour la commande historisee 'brewNumber' (colonne # du panel) de chaque equipement session actif. */
	private static function updateBrewNumbers(array $numberedSessions): void
	{
		$bySession = [];
		foreach (self::byType('jeefather') as $eq) {
			if ($eq->getConfiguration('type', 'device') === 'session') {
				$bySession[(string) $eq->getConfiguration('sessionId')] = $eq;
			}
		}
		foreach ($numberedSessions as $s) {
			$sid = (string) $s['id'];
			if (isset($bySession[$sid]) && $bySession[$sid]->getIsEnable() && isset($s['brewNumber'])) {
				$bySession[$sid]->checkAndUpdateCmd('brewNumber', $s['brewNumber']);
			}
		}
	}

	/**
	 * Equipement global unique (type 'global', logicalId 'global') : expose en un seul
	 * endroit si au moins une fermentation est en cours (anyFermenting, binaire) et
	 * combien (fermentingCount). Cree automatiquement au premier pull.
	 */
	public static function syncGlobalEquipment(array $sessions): void
	{
		$eq = null;
		foreach (self::byType('jeefather') as $e) {
			if ($e->getConfiguration('type', 'device') === 'global') { $eq = $e; break; }
		}
		if (!is_object($eq)) {
			$eq = new jeefather();
			$eq->setEqType_name('jeefather');
			$eq->setLogicalId('global');
			$eq->setConfiguration('type', 'global');
			$eq->setName('Fermentations en cours');
			$eq->setIsEnable(1);
			$eq->setIsVisible(1);
			$eq->save();
			log::add('jeefather', 'info', 'pullAll : equipement global "Fermentations en cours" cree (id=' . $eq->getId() . ')');
		}
		if (!$eq->getIsEnable()) return;
		$count = jeefatherParser::countFermenting($sessions);
		$eq->updateCmd('fermentingCount', $count);
		$eq->updateCmd('anyFermenting', $count > 0 ? 1 : 0, $count . ' session(s) en fermentation');
	}

	/**
	 * Migration : s'assure que chaque commande historisee (colonnes du panel) existe et
	 * est marquee historisee. Repare au premier pull les equipements crees avant cette
	 * option (ex. brewNumber manquant, statut non historise).
	 */
	private function ensureHistorized(): void
	{
		$type = $this->getConfiguration('type', 'device');
		$hist = jeefatherParser::historizedCmds($type);
		foreach ($hist as $lid) {
			if (!is_object($this->getCmd(null, $lid))) {
				$this->createCmds(); // recree les commandes manquantes
				break;
			}
		}
		foreach ($this->getCmd() as $cmd) {
			if (in_array($cmd->getLogicalId(), $hist, true) && !$cmd->getIsHistorized()) {
				$cmd->setIsHistorized(1);
				$cmd->save();
				log::add('jeefather', 'info', $this->getName() . ' : commande [' . $cmd->getLogicalId() . '] passee en historisee');
			}
		}
	}

	/**
	 * Recupere les donnees cloud et met a jour les commandes de l'equipement.
	 */
	public function pull(): void
	{
		$this->ensureHistorized();
		$type = $this->getConfiguration('type', 'device');
		if ($type === 'device') {
			$this->pullDevice();
		} elseif ($type === 'global') {
			$this->pullGlobal();
		} else {
			$this->pullSession();
		}
	}

	/**
	 * Met a jour une commande en loggant l'ancienne -> nouvelle valeur
	 * (info si changement, debug sinon) pour suivre les mises a jour du plugin.
	 */
	private function updateCmd(string $logicalId, $value, string $detail = ''): void
	{
		$cmd = $this->getCmd(null, $logicalId);
		$old = is_object($cmd) ? $cmd->execCmd() : null;
		$this->checkAndUpdateCmd($logicalId, $value);
		$suffix = $detail !== '' ? ' (' . $detail . ')' : '';
		if ((string) $old !== (string) $value) {
			log::add('jeefather', 'info', $this->getName() . ' [' . $logicalId . '] ' . var_export($old, true) . ' -> ' . var_export($value, true) . $suffix);
		} else {
			log::add('jeefather', 'debug', $this->getName() . ' [' . $logicalId . '] inchange ' . var_export($value, true) . $suffix);
		}
	}

	private function pullDevice(): void
	{
		$deviceId = $this->getConfiguration('deviceId');
		if (!$deviceId) {
			log::add('jeefather', 'warning', $this->getName() . ' : pullDevice sans deviceId configure');
			return;
		}
		log::add('jeefather', 'info', $this->getName() . ' : pull device ' . $deviceId);
		$devices = jeefather::getDevices();
		foreach ($devices as $d) {
			if ((string) $d['id'] !== (string) $deviceId) continue;
			log::add('jeefather', 'debug', $this->getName() . ' : device ' . $deviceId . ' recu du cloud : ' . json_encode($d, JSON_UNESCAPED_UNICODE));
			if ($d['temperature'] !== null) $this->updateCmd('temperature', $d['temperature']);
			if ($d['gravity'] !== null)     $this->updateCmd('gravity', $d['gravity']);
			if ($d['battery'] !== null)     $this->updateCmd('battery', $d['battery']);
			if ($d['lastUpdate'] !== null)  $this->updateCmd('lastUpdate', $d['lastUpdate']);
			if ($d['sessionId'] !== null)   $this->updateCmd('linkedSession', $d['sessionId']);
			if ($d['firmware'] !== null)    $this->updateCmd('firmware', $d['firmware']);
			$this->updateCmd('online', $d['online'] ? 1 : 0, 'last_heard=' . var_export($d['lastHeard'], true) . ', is_controller_linked=' . var_export($d['controllerLinked'], true));
			$this->refreshWidget();
			return;
		}
		$ids = implode(',', array_map(function ($d) { return (string) $d['id']; }, $devices));
		$this->updateCmd('online', 0, 'device absent de la liste cloud (ids vus : ' . ($ids !== '' ? $ids : 'aucun') . ')');
		log::add('jeefather', 'warning', $this->getName() . ' : device ' . $deviceId . ' non trouve dans la liste cloud (ids vus : ' . ($ids !== '' ? $ids : 'aucun') . ')');
	}

	private function pullSession(): void
	{
		$sessionId = $this->getConfiguration('sessionId');
		if (!$sessionId) {
			log::add('jeefather', 'warning', $this->getName() . ' : pullSession sans sessionId configure');
			return;
		}
		log::add('jeefather', 'info', $this->getName() . ' : pull session ' . $sessionId);
		$sessions = jeefather::getBrewSessions();
		foreach ($sessions as $s) {
			if ((string) $s['id'] !== (string) $sessionId) continue;
			$map = [
				'status', 'name' => 'sessionName', 'style', 'originalGravity', 'targetGravity',
				'fermentationStep', 'stepCount', 'fermentationStartDate', 'fermentationEndDate', 'conditionDate', 'recipeImage',
			];
			foreach ($map as $key => $cmdId) {
				// entree simple: key=int, value=logicalId ; paire: key=champ API, value=logicalId
				$field = is_int($key) ? $cmdId : $key;
				if (isset($s[$field]) && $s[$field] !== null && $s[$field] !== '') {
					$this->updateCmd($cmdId, $s[$field]);
				}
			}
			// binaire : 1 si statut 'fermenting' ET fin estimee (fermentationEndDate) non atteinte
			$this->updateCmd('fermenting', jeefatherParser::sessionIsFermenting($s) ? 1 : 0, 'status=' . var_export($s['status'], true) . ', end=' . var_export($s['fermentationEndDate'], true));
			// temperature actuelle = device lie a la session (brew_session_id / fermentation_devices)
			$temp = jeefatherParser::sessionCurrentTemperature($s, jeefather::getDevices());
			if ($temp !== null) $this->updateCmd('temperature', $temp);
			$this->updateCmd('online', 1);
			$this->refreshWidget();
			return;
		}
		$ids = implode(',', array_map(function ($s) { return (string) $s['id']; }, $sessions));
		$this->updateCmd('online', 0, 'session absente de la liste cloud (ids vus : ' . ($ids !== '' ? $ids : 'aucune') . ')');
		log::add('jeefather', 'warning', $this->getName() . ' : session ' . $sessionId . ' non trouvee dans la liste cloud (ids vus : ' . ($ids !== '' ? $ids : 'aucune') . ')');
	}

	/** Equipement global : recalcule depuis les brew sessions cloud (bouton Rafraichir). */
	private function pullGlobal(): void
	{
		self::syncGlobalEquipment(jeefather::getBrewSessions());
	}

	/* ---------------------------------------------------------------------
	 * Cycle de vie eqLogic : creation des commandes selon le type
	 * ------------------------------------------------------------------- */

	/* Consultation seule : le nom de l'equipement est re-synchronise depuis le cloud
	 * a chaque sauvegarde (le champ est aussi en lecture seule dans l'UI). */
	public function preSave(): void
	{
		$name = $this->cloudName();
		if ($name !== null && $name !== '') {
			$this->setName($name);
		}
	}

	/** Nom cloud de l'equipement (device ou session), avec l'id entre parentheses. */
	private function cloudName(): ?string
	{
		$type = $this->getConfiguration('type', 'device');
		if ($type === 'global') return null; // nom fixe, non synchronise depuis le cloud
		if ($type === 'device') {
			$deviceId = $this->getConfiguration('deviceId');
			if (!$deviceId) return null;
			foreach (jeefather::getDevices() as $d) {
				if ((string) $d['id'] === (string) $deviceId) return $d['name'] . ' (#' . $d['id'] . ')';
			}
		} else {
			$sessionId = $this->getConfiguration('sessionId');
			if (!$sessionId) return null;
			if (self::$syncSessionsCache !== null) {
				foreach (self::$syncSessionsCache as $s) {
					if ((string) $s['id'] === (string) $sessionId) return $s['name'] . ' (#' . $s['id'] . ')';
				}
				return null;
			}
			foreach (jeefather::getBrewSessions() as $s) {
				if ((string) $s['id'] === (string) $sessionId) return $s['name'] . ' (#' . $s['id'] . ')';
			}
		}
		return null;
	}

	public function postSave(): void
	{
		$this->createCmds();
	}

	private function createCmds(): void
	{
		$type = $this->getConfiguration('type', 'device');

		// supprime les commandes orphelines si le type a change (device <-> session <-> global)
		if ($type === 'device') {
			$keep = ['temperature', 'gravity', 'battery', 'online', 'lastUpdate', 'linkedSession', 'firmware'];
		} elseif ($type === 'global') {
			$keep = ['anyFermenting', 'fermentingCount', 'refresh'];
		} else {
			$keep = ['brewNumber', 'temperature', 'status', 'fermenting', 'sessionName', 'style', 'originalGravity', 'targetGravity', 'fermentationStep', 'stepCount', 'fermentationStartDate', 'fermentationEndDate', 'conditionDate', 'recipeImage', 'online', 'refresh'];
		}
		foreach ($this->getCmd() as $cmd) {
			if (!in_array($cmd->getLogicalId(), $keep, true)) {
				$cmd->remove();
			}
		}

		if ($type === 'device') {
			$this->addCmd('temperature', 'Température', 'numeric', '°C', ['minValue' => -5, 'maxValue' => 60]);
			$this->addCmd('gravity', 'Gravité (SG)', 'numeric', '', ['minValue' => 0.990, 'maxValue' => 1.120]);
			$this->addCmd('battery', 'Batterie', 'numeric', '%', ['minValue' => 0, 'maxValue' => 100]);
			$this->addCmd('online', 'En ligne', 'binary');
			$this->addCmd('lastUpdate', 'Dernière mesure', 'string');
			$this->addCmd('linkedSession', 'Session liée (id)', 'string');
			$this->addCmd('firmware', 'Firmware', 'string');
		} elseif ($type === 'global') {
			$this->addCmd('anyFermenting', 'Fermentation en cours', 'binary');
			$this->addCmd('fermentingCount', 'Nombre de fermentations en cours', 'numeric', '', ['minValue' => 0, 'maxValue' => 100]);
			$this->addCmd('refresh', 'Rafraîchir', 'action', '', ['subtype' => 'other']);
		} else {
			$this->addCmd('brewNumber', 'Numéro de brassin', 'numeric', '');
			$this->addCmd('temperature', 'Température actuelle', 'numeric', '°C', ['minValue' => -5, 'maxValue' => 60]);
			$this->addCmd('status', 'Statut', 'string');
			$this->addCmd('fermenting', 'Fermentation en cours', 'binary');
			$this->addCmd('sessionName', 'Nom du brassin', 'string');
			$this->addCmd('style', 'Style', 'string');
			$this->addCmd('originalGravity', 'Densité initiale (OG)', 'numeric', '', ['minValue' => 0.990, 'maxValue' => 1.120]);
			$this->addCmd('targetGravity', 'Densité finale (FG)', 'numeric', '', ['minValue' => 0.990, 'maxValue' => 1.120]);
			$this->addCmd('fermentationStep', 'Étapes de fermentation (JSON)', 'string');
			$this->addCmd('stepCount', 'Nombre d’étapes', 'numeric', '');
			$this->addCmd('fermentationStartDate', 'Début fermentation', 'string');
			$this->addCmd('fermentationEndDate', 'Fin estimée (début + étapes)', 'string');
			$this->addCmd('conditionDate', 'Date conditionnement', 'string');
			$this->addCmd('recipeImage', 'Image recette', 'string');
			$this->addCmd('online', 'En ligne', 'binary');

			$this->addCmd('refresh', 'Rafraîchir', 'action', '', ['subtype' => 'other']);
		}
	}

	private function addCmd(string $logicalId, string $name, string $type, string $unite = '', array $opts = []): ?jeefatherCmd
	{
		$cmd = $this->getCmd(null, $logicalId);
		if (!is_object($cmd)) {
			$cmd = new jeefatherCmd();
			$cmd->setLogicalId($logicalId);
			$cmd->setEqLogic_id($this->getId());
		}
		$cmd->setName($name);
		if ($type === 'binary') {
			$cmd->setType('info');
			$cmd->setSubType('binary');
		} elseif ($type === 'action') {
			$cmd->setType('action');
			$cmd->setSubType($opts['subtype'] ?? 'other');
		} elseif ($type === 'message') {
			$cmd->setType('action');
			$cmd->setSubType('message');
		} else {
			$cmd->setType('info');
			$cmd->setSubType($type === 'numeric' ? 'numeric' : 'string');
		}
		if ($unite !== '') $cmd->setUnite($unite);
		if (isset($opts['minValue'])) $cmd->setConfiguration('minValue', $opts['minValue']);
		if (isset($opts['maxValue'])) $cmd->setConfiguration('maxValue', $opts['maxValue']);
		// historisation automatique : chaque valeur historisee suit historizedCmds() (colonnes du panel)
		if ($type !== 'action' && in_array($logicalId, jeefatherParser::historizedCmds($this->getConfiguration('type', 'device')), true)) {
			$opts['historized'] = true;
		}
		if (!empty($opts['historized'])) $cmd->setIsHistorized(1);
		$cmd->save();
		return $cmd;
	}

	/* Pas de toHtml() custom : on laisse le core rendre la tuile dashboard standard
	 * (titre = nom de l'equipement + widgets de commandes avec leurs titres). */
}

/* Convention Jeedom : la classe commande vit dans le MEME fichier que la classe eqLogic */
class jeefatherCmd extends cmd
{
	public function execute($_options = []): void
	{
		$eq = $this->getEqLogic();
		if (!is_object($eq)) return;
		$logicalId = $this->getLogicalId();

		switch ($logicalId) {
			case 'refresh':
				$eq->pull();
				break;
		}
	}
}
