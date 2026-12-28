<?php 

/**
 * tournaments module
 * results of a round of a tournament
 *
 * Part of »Zugzwang Project«
 * https://www.zugzwang.org/modules/tournaments
 *
 * @author Gustaf Mossakowski <gustaf@koenige.org>
 * @copyright Copyright © 2012-2017, 2019-2024, 2026 Gustaf Mossakowski
 * @license http://opensource.org/licenses/lgpl-3.0.html LGPL-3.0
 */


function mod_tournaments_round($params, $vars, $event) {
	if (count($params) !== 3) return false;
	if (!is_numeric($params[2])) return false;

	$sql = 'SELECT events.event AS round_event, events.runde_no
			, (SELECT IF(COUNT(standing_id), 1, NULL) FROM standings
				WHERE standings.event_id = main_events.event_id
				AND standings.runde_no = events.runde_no
			) AS tabelle
			, (SELECT IF(COUNT(partie_id), 1, NULL) FROM partien
				WHERE partien.event_id = main_events.event_id
				AND ISNULL(weiss_ergebnis)
				AND partien.runde_no = events.runde_no
			) AS live
			, tournaments.livebretter
			, events.date_begin
			, DATE_FORMAT(events.time_begin, "%%H:%%i") AS time_begin
			, DATE_FORMAT(events.time_end, "%%H:%%i") AS time_end
			, IF (CONCAT(events.date_begin, " ", events.time_begin) > NOW(), 1, NULL) AS auslosung
		FROM events
		LEFT JOIN events main_events
			ON events.main_event_id = main_events.event_id
		LEFT JOIN tournaments
			ON main_events.event_id = tournaments.event_id
		LEFT JOIN events_websites
			ON events_websites.event_id = main_events.event_id
			AND events_websites.website_id = /*_SETTING website_id _*/
		WHERE main_events.event_id = %d
		AND NOT ISNULL(events_websites.website_id)
		AND events.runde_no = %d
	';
	$sql = sprintf($sql, $event['event_id'], $params[2]);
	$round = wrap_db_fetch($sql);
	if (!$round) return false;
	$event = array_merge($event, $round);
	mf_tournaments_cache($event['duration']);

	if (wrap_setting('tournaments_type_single'))
		$event = mod_tournaments_round_single($event);
	else
		$event = mod_tournaments_round_team($event);
	if (!$event) return false;

	$page['head'] = '';
	if (mf_tournaments_current_round($event['event_id']) < $event['runde_no']) {
		// @todo ausgestellt, muß aber wieder an wenn keine Live–Übertragung
//		$page['head'] .= sprintf(
//			"\t<meta http-equiv='refresh' content='60; URL=%s%s%s/'>\r", wrap_setting('host_base'), wrap_path('events_events'), wrap_brick('parameter')
//		);
		if (wrap_setting('tournaments_type_single')) {
			$event['live_date'] = mf_tournaments_last_update($event['partien']);
		} else {
			$event['live_date'] = NULL;
			foreach ($event['paarungen'] as $pairing)
				$event['live_date'] = mf_tournaments_last_update($pairing['bretter'] ?? [], $event['live_date']);
		}
	}

	if (!empty($event['auslosung']))
		$page['title'] = $event['event'].' '.$event['year'].', Auslosung '.$event['round_event'];
	else
		$page['title'] = $event['event'].' '.$event['year'].', Ergebnisse '.$event['round_event'];
	$page['dont_show_h1'] = true;
	$page['breadcrumbs'][]['title'] = $event['round_event'];
	if (array_key_exists($event['runde_no'] + 1, $event['runden'])) {
		$event['next'] = $event['runde_no'] + 1;
		$page['link']['next'][0]['href'] = '../'.$event['next'].'/';
		$page['link']['next'][0]['title'] = $event['next'].'. Runde';
	}
	if (array_key_exists($event['runde_no'] - 1, $event['runden'])) {
		$event['prev'] = $event['runde_no'] - 1;
		$page['link']['prev'][0]['href'] = '../'.$event['prev'].'/';
		$page['link']['prev'][0]['title'] = $event['prev'].'. Runde';
	}

	if (wrap_setting('tournaments_type_team')) {
		$page['text'] = wrap_template('round-team', $event);
	} else {
		$page['text'] = wrap_template('round-single', $event);
	}
	return $page;
}

/**
 * get round data for single event
 *
 * @param array $event
 * @return array
 */
function mod_tournaments_round_single($event) {
	$sql = 'SELECT DISTINCT partien.runde_no
		FROM partien
		WHERE partien.event_id = %d
		ORDER BY partien.runde_no';
	$sql = sprintf($sql, $event['event_id']);
	$event['runden'] = wrap_db_fetch($sql, 'runde_no', 'single value');

	$sql = wrap_sql_query('tournaments_games');
	$sql = sprintf($sql, $event['event_id'], sprintf('runde_no = %d', $event['runde_no']));
	$event['partien'] = wrap_db_fetch($sql, 'partie_id');

	$event['show_brett_no'] = false;
	$event['show_dwz'] = false;
	$event['show_elo'] = false;
	foreach ($event['partien'] as $partie_id => $partie) {
		if ($partie['brett_no']) $event['show_brett_no'] = true;
		if ($partie['heim_dwz'] OR $partie['auswaerts_dwz']) $event['show_dwz'] = true;
		if ($partie['heim_elo'] OR $partie['auswaerts_elo']) $event['show_elo'] = true;
		if ($event['livebretter']) {
			$event['partien'][$partie_id]['live'] = mf_tournaments_live_board(
				$event['livebretter'], $partie['brett_no']
			);
		}
		$event['partien'][$partie_id]['runde_no'] = $event['runde_no'];
	}
	foreach ($event['partien'] as $partie_id => $partie) {
		if ($event['show_brett_no']) $event['partien'][$partie_id]['show_brett_no'] = true;
		if ($event['show_dwz']) $event['partien'][$partie_id]['show_dwz'] = true;
		if ($event['show_elo']) $event['partien'][$partie_id]['show_elo'] = true;
	}

	return $event;
}

/**
 * get round data for team event
 *
 * @param array $event
 * @return array
 */
function mod_tournaments_round_team($event) {
	wrap_include('team-registration', 'tournaments');

	$sql = 'SELECT DISTINCT paarungen.runde_no
		FROM paarungen
		WHERE paarungen.event_id = %d
		ORDER BY paarungen.runde_no';
	$sql = sprintf($sql, $event['event_id']);
	$event['runden'] = wrap_db_fetch($sql, 'runde_no', 'single value');

	$sql = 'SELECT paarung_id, tisch_no
		, IF(heim_teams.spielfrei = "ja", "", heim_teams.identifier) AS heim_kennung
		, CONCAT(heim_teams.team, IFNULL(CONCAT(" ", heim_teams.team_no), "")) AS heim_team
		, IF(auswaerts_teams.spielfrei = "ja",
			IF(tournaments.pairing_bye_scoring = "none", 0,
				IF(tournaments.pairing_bye_scoring = "draw", bretter_min / 2, bretter_min)
			),
			IF(heim_teams.spielfrei = "ja", 0, SUM(heim_wertung))
		) AS heim_m_ergebnis
		, IF(auswaerts_teams.spielfrei = "ja", "", auswaerts_teams.identifier) AS auswaerts_kennung
		, CONCAT(auswaerts_teams.team, IFNULL(CONCAT(" ", auswaerts_teams.team_no), "")) AS auswaerts_team
		, IF(heim_teams.spielfrei = "ja",
			IF(tournaments.pairing_bye_scoring = "none", 0,
				IF(tournaments.pairing_bye_scoring = "draw", bretter_min / 2, bretter_min)
			),
			IF(auswaerts_teams.spielfrei = "ja", 0, SUM(auswaerts_wertung))
		) AS auswaerts_m_ergebnis
		FROM paarungen
		LEFT JOIN teams heim_teams
			ON paarungen.heim_team_id = heim_teams.team_id
		LEFT JOIN teams auswaerts_teams
			ON paarungen.auswaerts_team_id = auswaerts_teams.team_id
		LEFT JOIN partien USING (paarung_id)
		LEFT JOIN tournaments
			ON tournaments.event_id = paarungen.event_id
		WHERE paarungen.event_id = %d AND paarungen.runde_no = %d
		GROUP BY paarung_id
		ORDER BY tisch_no';
	$sql = sprintf($sql, $event['event_id'], $event['runde_no']);
	$event['paarungen'] = wrap_db_fetch($sql, 'paarung_id');
	if (!$event['paarungen']) return [];

	$event['live_url'] = mod_tournaments_round_live_url($event);

	$lineup = mf_tournaments_team_lineup($event);
	if (!$lineup) {
		$sql = wrap_sql_query('tournaments_games');
		$sql = sprintf($sql, $event['event_id'], sprintf('runde_no = %d', $event['runde_no']));
		$partien = wrap_db_fetch($sql, ['paarung_id', 'partie_id']);
	} else {
		$partien = [];
	}

	foreach ($partien as $paarung_id => $bretter) {
		foreach ($bretter as $partie_id => $brett) {
			if ($event['live_url']) {
				// Liveübertragung, nur für aktuelle Runde
				$bretter[$partie_id]['live'] = mf_tournaments_live_board(
					$event['livebretter'], $brett['brett_no'],
					$event['paarungen'][$paarung_id]['tisch_no']
				);
				if ($bretter[$partie_id]['live']) {
					$event['paarungen'][$paarung_id]['live_match'] = true;
					$event['paarungen'][$paarung_id]['live_url'] = $event['live_url'];
				}
			}
			$bretter[$partie_id]['runde_no'] = $event['runde_no'];
			$bretter[$partie_id]['tisch_no'] = $event['paarungen'][$paarung_id]['tisch_no'];
			$bretter[$partie_id]['live_game'] = mod_tournaments_round_live_game($brett);
		}
		$event['paarungen'][$paarung_id]['bretter'] = $bretter;
	}

	return $event;
}

/**
 * unfinished game with a PGN, shown as italic live on the round page
 *
 * @param array $brett
 * @return bool
 */
function mod_tournaments_round_live_game($brett) {
	if (empty($brett['partie'])) return false;
	if ($brett['heim_ergebnis'] !== null AND $brett['heim_ergebnis'] !== '') return false;
	if ($brett['auswaerts_ergebnis'] !== null AND $brett['auswaerts_ergebnis'] !== '') return false;
	return true;
}

/**
 * live boards URL if this round's live games are running
 *
 * @param array $event
 * @return string
 */
function mod_tournaments_round_live_url($event) {
	if (empty($event['livebretter'])) return '';
	if (empty($event['live'])) return '';
	if (empty($event['identifier'])) return '';
	$live_round = mf_tournaments_live_round($event['event_id']);
	if (!$live_round) return '';
	if ($live_round != $event['runde_no']) return '';
	$url = wrap_path('tournaments_liveboards', $event['identifier']);
	if (!$url) return '';
	return $url;
}
