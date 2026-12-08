<?php
/* Harnais de test du parsing de l'API cloud Grainfather (fixtures anonymisees).
* Usage : php tests/test_parser.php   (aucune dependance au core Jeedom, PHP 7.4+)
* Exit code 0 si tout passe, 1 sinon.
*/

require_once dirname(__FILE__) . '/../core/class/jeefather_parser.class.php';

$failures = 0;
function check(string $label, $expected, $actual): void
{
	global $failures;
	if ($expected === $actual) {
		echo "OK   $label\n";
	} else {
		$failures++;
		echo "FAIL $label : attendu " . var_export($expected, true) . ", obtenu " . var_export($actual, true) . "\n";
	}
}

$fix = function (string $f): array {
	return json_decode(file_get_contents(dirname(__FILE__) . '/fixtures/' . $f), true);
};

// --- login (reponse fictive: {id, first_name, ..., api_token}) ---
$login = $fix('login.json');
check('token extrait du login', 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.exemple', jeefatherParser::extractToken($login));
check('token absent si reponse vide', null, jeefatherParser::extractToken([]));

// --- devices (racine = tableau direct, last_temperature/last_sg en string) ---
$devicesPayload = $fix('fermentation-devices.json');
$devices = array_map(function ($d) { return jeefatherParser::extractDevice($d); }, jeefatherParser::extractDevices($devicesPayload));
check('nb devices', 2, count($devices));
check('device 1 id', '1001', $devices[0]['id']);
check('device 1 name', 'Controleur', $devices[0]['name']);
check('device 1 temp null', null, $devices[0]['temperature']);
check('device 1 online via is_controller_linked', true, $devices[0]['online']);
check('device 1 firmware', '2.8', $devices[0]['firmware']);
check('device 1 sessionId', '5001', $devices[0]['sessionId']);
check('device 2 temperature (last_temperature string)', 20.5, $devices[1]['temperature']);
check('device 2 gravity (last_sg string)', 1.01, $devices[1]['gravity']);
check('device 2 online via last_heard', true, $devices[1]['online']);
check('device 2 lastUpdate (data_updated_at)', '2026-11-03 11:06:50', $devices[1]['lastUpdate']);

// --- sessions (enveloppe Laravel {data, next_page_url}) ---
$page1 = $fix('brew-sessions-page1.json');
$sessions = array_map(function ($s) { return jeefatherParser::extractSession($s); }, jeefatherParser::extractSessions($page1));
check('nb sessions page 1', 2, count($sessions));
check('session 5001 statut 20 -> fermenting', 'fermenting', $sessions[0]['status']);
check('session 5001 isFermenting (statut fermenting)', true, $sessions[0]['isFermenting']);
check('session 5001 nom (session_name)', 'Batch #1', $sessions[0]['name']);
check('session 5001 style (recipe_style)', 'IPA exemple', $sessions[0]['style']);
check('session 5001 OG', 1.04, $sessions[0]['originalGravity']);
check('session 5001 FG', 1.01, $sessions[0]['targetGravity']);
check('session 5001 stepCount', 1, $sessions[0]['stepCount']);
check('session 5001 image recette', 'https://community.grainfather.com/recipes/9001/image.jpg', $sessions[0]['recipeImage']);
check('session 5001 devices lies (fermentation_devices)', ['1001', '1002'], $sessions[0]['devices']);
check('session 5001 temperature actuelle (device 1002 lie via brew_session_id)', 20.5, jeefatherParser::sessionCurrentTemperature($sessions[0], $devices));
check('session 5002 sans device lie -> null', null, jeefatherParser::sessionCurrentTemperature($sessions[1], $devices));
check('session sans id, device via fermentation_devices', 20.5, jeefatherParser::sessionCurrentTemperature(['fermentation_devices' => [1002]], $devices));
// start 2026-08-09T12:15:28Z + 10080 min (time_unit_id 30 = minutes) = +7 jours
check('session 5001 endDate estimee', '2026-08-16 12:15:28', $sessions[0]['fermentationEndDate']);
check('session 5002 statut 40 -> completed', 'completed', $sessions[1]['status']);
check('session 5002 isFermenting (completed)', false, $sessions[1]['isFermenting']);
check('next_page_url -> path', '/2/brew-sessions?page=2', jeefatherParser::nextPagePath($page1['next_page_url']));
$page2 = $fix('brew-sessions-page2.json');
check('next_page_url null -> null', null, jeefatherParser::nextPagePath($page2['next_page_url']));
$s2 = jeefatherParser::extractSession(jeefatherParser::extractSessions($page2)[0]);
check('session page2 statut 30 -> conditioning', 'conditioning', $s2['status']);
check('session 5003 isFermenting (conditioning)', false, $s2['isFermenting']);

// --- numeros de brassin : 1..N par date de creation (created_at), repli sur id ---
check('session 5001 createdAt', '2026-08-01T10:00:00.000000Z', $sessions[0]['createdAt']);
$all = array_merge($sessions, [$s2]);
$numbered = jeefatherParser::assignBrewNumbers($all);
$byId = [];
foreach ($numbered as $s) { $byId[$s['id']] = $s['brewNumber']; }
check('brassin le plus ancien (5002, 2026-02-01) -> #1', 1, $byId['5002']);
check('session 5001 (2026-08-01) -> #2', 2, $byId['5001']);
check('session 5003 (2026-09-01) -> #3', 3, $byId['5003']);

// --- statuts ---
check('status 5 -> planning', 'planning', jeefatherParser::statusToText(5));
check('status 10 -> brewing', 'brewing', jeefatherParser::statusToText(10));
check('status 35 -> serving', 'serving', jeefatherParser::statusToText(35));
check('status inconnu 99 -> status_99', 'status_99', jeefatherParser::statusToText(99));
check('status texte', 'fermenting', jeefatherParser::statusToText('fermenting'));
check('status null', null, jeefatherParser::statusToText(null));

// --- visibilite des etats de brassin dans le panel (option jeefather::panelHide_<statut>) ---
check('PANEL_STATUSES : 6 etats connus', 6, count(jeefatherParser::PANEL_STATUSES));
check('aucun etat masque -> tous visibles', ['planning', 'brewing', 'fermenting', 'conditioning', 'serving', 'completed'], jeefatherParser::visiblePanelStatuses([]));
check('fermenting masque -> absent de la liste', ['planning', 'brewing', 'conditioning', 'serving', 'completed'], jeefatherParser::visiblePanelStatuses(['fermenting']));
check('tous masques -> liste vide', [], jeefatherParser::visiblePanelStatuses(jeefatherParser::PANEL_STATUSES));
$visPanel = jeefatherParser::visiblePanelStatuses(['completed']);
$filteredPanel = jeefatherParser::filterSessionsByVisibleStatus($all, $visPanel);
check('filtre panel : completed masque, session 5002 exclue', ['5001', '5003'], array_map(function ($s) { return $s['id']; }, $filteredPanel));
$filteredUnknown = jeefatherParser::filterSessionsByVisibleStatus(array_merge($all, [['id' => '9999', 'status' => 'status_99']]), $visPanel);
check('statut inconnu (status_99) jamais masque', ['5001', '5003', '9999'], array_map(function ($s) { return $s['id']; }, $filteredUnknown));
check('filtre panel : aucun masque -> toutes les sessions', 3, count(jeefatherParser::filterSessionsByVisibleStatus($all, jeefatherParser::visiblePanelStatuses([]))));

// --- indicateur global : au moins une fermentation en cours ---
// 5001 (statut fermenting) a une fin estimee au 2026-08-16 12:15:28 UTC (computeEndDate)
$nowPendant = strtotime('2026-08-10 00:00:00 UTC');
$nowApres = strtotime('2026-12-08 00:00:00 UTC');
check('countFermenting pendant la periode (now=2026-08-10)', 1, jeefatherParser::countFermenting($all, $nowPendant));
check('anyFermenting pendant la periode', true, jeefatherParser::anyFermenting($all, $nowPendant));
check('countFermenting APRES fin estimee -> 0 (statut cloud encore fermenting)', 0, jeefatherParser::countFermenting($all, $nowApres));
check('anyFermenting apres fin estimee -> false', false, jeefatherParser::anyFermenting($all, $nowApres));
check('sessionIsFermenting: statut non fermenting -> false meme avec fin future', false, jeefatherParser::sessionIsFermenting(['status' => 'completed', 'fermentationEndDate' => '2099-01-01 00:00:00'], $nowPendant));
check('sessionIsFermenting: fermenting sans fin estimee -> true', true, jeefatherParser::sessionIsFermenting(['status' => 'fermenting'], $nowApres));
check('sessionIsFermenting: fermenting, fin estimee future -> true', true, jeefatherParser::sessionIsFermenting(['status' => 'fermenting', 'fermentationEndDate' => '2099-01-01 00:00:00'], $nowPendant));
check('sessionIsFermenting: fermenting, fin estimee passee -> false', false, jeefatherParser::sessionIsFermenting(['status' => 'fermenting', 'fermentationEndDate' => '2020-01-01 00:00:00'], $nowPendant));
check('sessionIsFermenting: fin estimee avec Z (UTC) passee -> false', false, jeefatherParser::sessionIsFermenting(['status' => 'fermenting', 'fermentationEndDate' => '2020-01-01T00:00:00Z'], $nowPendant));
check('sessionIsFermenting: fin estimee illisible -> se fie au statut (true)', true, jeefatherParser::sessionIsFermenting(['status' => 'fermenting', 'fermentationEndDate' => 'nimp'], $nowApres));
check('countFermenting (liste vide)', 0, jeefatherParser::countFermenting([]));
check('anyFermenting false si aucune session en fermentation', false, jeefatherParser::anyFermenting([['status' => 'completed'], ['status' => 'planning']]));
check('countFermenting via isFermenting sans date (2 sessions)', 2, jeefatherParser::countFermenting([['isFermenting' => true], ['isFermenting' => true, 'status' => 'fermenting']]));
check('countFermenting ignore les sessions sans statut', 0, jeefatherParser::countFermenting([['id' => '1'], ['status' => null]]));

// --- historisation : chaque valeur du panel a une commande historisee ---
$histSession = jeefatherParser::historizedCmds('session');
check('commandes session historisees = colonnes du panel', ['brewNumber', 'sessionName', 'status', 'fermenting', 'temperature', 'originalGravity', 'targetGravity', 'stepCount', 'fermentationStartDate', 'fermentationEndDate', 'conditionDate'], $histSession);
check('commandes device historisees', ['temperature', 'gravity', 'battery', 'online'], jeefatherParser::historizedCmds('device'));
check('commandes global historisees (indicateur unique)', ['anyFermenting', 'fermentingCount'], jeefatherParser::historizedCmds('global'));
// mapping champ extractSession -> logicalId de la commande du panel
$panelFieldMap = ['name' => 'sessionName', 'status' => 'status', 'originalGravity' => 'originalGravity', 'targetGravity' => 'targetGravity', 'stepCount' => 'stepCount', 'fermentationStartDate' => 'fermentationStartDate', 'fermentationEndDate' => 'fermentationEndDate', 'conditionDate' => 'conditionDate'];
foreach ($panelFieldMap as $field => $logicalId) {
	check("champ panel '$field' -> commande historisee '$logicalId'", true, in_array($logicalId, $histSession, true));
}
check('temperature du panel (calculee via device) historisee', true, in_array('temperature', $histSession, true));
check('brewNumber (colonne # du panel) historise', true, in_array('brewNumber', $histSession, true));
check('binaire fermenting historisee (courbe 0/1 des periodes de fermentation)', true, in_array('fermenting', $histSession, true));

echo $failures === 0 ? "\nTOUS LES TESTS PASSENT\n" : "\n$failures ECHEC(S)\n";
exit($failures === 0 ? 0 : 1);
