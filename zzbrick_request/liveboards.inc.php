<?php 

/**
 * tournaments module
 * interactive boards with live games of the current round
 *
 * Part of »Zugzwang Project«
 * https://www.zugzwang.org/modules/tournaments
 *
 * @author Gustaf Mossakowski <gustaf@koenige.org>
 * @copyright Copyright © 2026 Gustaf Mossakowski
 * @license http://opensource.org/licenses/lgpl-3.0.html LGPL-3.0
 */


/**
 * interactive boards with live games of all tournaments of an event
 *
 * %%% request liveboards * *=event %%%
 * @param array $params
 *		int [0]: year
 *		string [1]: event identifier
 * @param array $settings
 * @param array $data
 * @return array
 */
function mod_tournaments_liveboards($params, $settings, $data) {
	if (count($params) !== 2) return false;

	$series_tournaments = mod_tournaments_liveboards_tournaments($data['event_id']);
	$tournaments = $series_tournaments;
	if (!$tournaments) {
		$sql = 'SELECT events.event_id, events.identifier, events.event
				, IF((DATE_SUB(CURDATE(), INTERVAL /*_SETTING tournaments_live_games_show_for_days _*/ DAY) <= events.date_end), 1, NULL) AS current
			FROM tournaments
			LEFT JOIN events USING (event_id)
			WHERE tournaments.event_id = %d
			AND NOT ISNULL(livebretter)';
		$sql = sprintf($sql, $data['event_id']);
		$tournaments = wrap_db_fetch($sql, 'event_id');
	}
	if (!$tournaments) return false;

	foreach ($tournaments as $event_id => $tournament) {
		if (mf_tournaments_live_current($tournament)) continue;
		unset($tournaments[$event_id]);
	}
	if (!$tournaments) mf_tournaments_live_over();

	$links = [];
	$live_round = false;
	foreach ($tournaments as $event_id => $tournament) {
		// without a live round, live.pgn would contain all games
		if (!mf_tournaments_live_round($event_id)) continue;
		$live_round = true;
		$url = wrap_path('tournaments_pgns', [$tournament['identifier'], 'live'], ['check_rights' => false]);
		if (!$url) continue;
		$links[] = ['url' => $url, 'id' => $tournament['identifier']];
	}
	if (!$links AND !$live_round) return mod_tournaments_liveboards_not_started($data, $tournaments);
	if (!$links) return false;

	wrap_package_activate('chess');
	wrap_include('zzbrick_request/pgnviewer', 'chess');
	$page = mod_chess_pgnviewer($links);
	if (!$page) return false;
	$page['title'] = $data['event'].' '.$data['year'].', Livepartien';
	$page['dont_show_h1'] = true;
	$data['live_nav'] = mod_tournaments_liveboards_nav($data, $tournaments);
	if (!$series_tournaments) $data += mod_tournaments_liveboards_round($data);
	$page['text'] = wrap_template('liveboards', $data).$page['text'];
	return $page;
}

/**
 * current live round and start time for a single tournament
 *
 * @param array $data
 * @return array
 */
function mod_tournaments_liveboards_round($data) {
	if (empty($data['event_id']) OR empty($data['identifier'])) return [];
	$runde_no = mf_tournaments_live_round($data['event_id']);
	if (!$runde_no) return [];

	$sql = 'SELECT runde_no
			, date_begin AS round_start_date
			, DATE_FORMAT(time_begin, "%%H:%%i") AS round_start_time
			, DATE_FORMAT(time_end, "%%H:%%i") AS round_end_time
		FROM events
		WHERE main_event_id = %d
		AND runde_no = %d
		AND event_category_id = /*_ID categories event/round _*/';
	$sql = sprintf($sql, $data['event_id'], $runde_no);
	$round = wrap_db_fetch($sql);
	if (!$round) return [];

	$url = wrap_path('tournaments_tournamentdetails', $data['identifier']);
	if ($url) $round['round_url'] = rtrim($url, '/').'/runde/'.$runde_no.'/';
	return $round;
}

/**
 * show the live page before the first live round has started
 *
 * @param array $data
 * @param array $tournaments
 * @return array
 */
function mod_tournaments_liveboards_not_started($data, $tournaments) {
	$data['not_started'] = true;
	$sql = 'SELECT date_begin AS start_date
			, TIME_FORMAT(time_begin, "%%H:%%i") AS start_time
			, IF(CONCAT(date_begin, " ", IFNULL(time_begin, "00:00:00")) > NOW(), 1, NULL) AS start_future
		FROM events
		WHERE main_event_id IN (%s)
		AND event_category_id = /*_ID categories event/round _*/
		ORDER BY date_begin, time_begin
		LIMIT 1';
	$sql = sprintf($sql, implode(',', array_map('intval', array_keys($tournaments))));
	$round = wrap_db_fetch($sql);
	if ($round) $data += $round;

	$page['title'] = $data['event'].' '.$data['year'].', Livepartien';
	$page['dont_show_h1'] = true;
	$data['live_nav'] = mod_tournaments_liveboards_nav($data, $tournaments);
	$page['text'] = wrap_template('liveboards', $data);
	return $page;
}

/**
 * live page links for a series and its current tournaments
 *
 * @param array $data
 * @param array $tournaments
 * @return array
 */
function mod_tournaments_liveboards_nav($data, $tournaments) {
	if (empty($data['event_id'])) return [];

	if (!empty($data['main_event_id'])) {
		$series = mod_tournaments_liveboards_main_event($data['main_event_id']);
		if (!$series) return [];
		$series_identifier = $series['identifier'];
		$series_title = !empty($series['series_short']) ? $series['series_short'] : $series['event'];
		$tournaments = mod_tournaments_liveboards_tournaments($data['main_event_id']);
	} else {
		$series_identifier = $data['identifier'] ?? '';
		$series_title = !empty($data['series_short']) ? $data['series_short'] : ($data['event'] ?? '');
		$first = $tournaments ? reset($tournaments) : [];
		if (empty($first['identifier']) OR $first['identifier'] === $series_identifier)
			$tournaments = mod_tournaments_liveboards_tournaments($data['event_id']);
	}
	if (!$series_identifier OR !$series_title OR !$tournaments) return [];

	$nav = [];
	$url = wrap_path('tournaments_liveboards', $series_identifier);
	if ($url) {
		$nav[] = [
			'title' => $series_title,
			'url' => $url,
			'current' => empty($data['main_event_id']) ? 1 : NULL,
		];
	}
	foreach ($tournaments as $tournament) {
		if (empty($tournament['identifier']) OR empty($tournament['event'])) continue;
		if (!mf_tournaments_live_current($tournament)) continue;
		$url = wrap_path('tournaments_liveboards', $tournament['identifier']);
		if (!$url) continue;
		$nav[] = [
			'title' => $tournament['event'],
			'url' => $url,
			'current' => ($data['event_id'] == $tournament['event_id']) ? 1 : NULL,
		];
	}
	if (count($nav) < 2) return [];
	return $nav;
}

/**
 * tournaments of a series that have live boards
 *
 * @param int $event_id
 * @return array
 */
function mod_tournaments_liveboards_tournaments($event_id) {
	$sql = 'SELECT events.event_id, events.identifier, events.event
			, IF((DATE_SUB(CURDATE(), INTERVAL /*_SETTING tournaments_live_games_show_for_days _*/ DAY) <= events.date_end), 1, NULL) AS current
		FROM tournaments
		LEFT JOIN events USING (event_id)
		LEFT JOIN categories series
			ON events.series_category_id = series.category_id
		WHERE main_event_id = %d
		AND NOT ISNULL(livebretter)
		ORDER BY series.sequence';
	$sql = sprintf($sql, $event_id);
	$tournaments = wrap_db_fetch($sql, 'event_id');
	if (!$tournaments) return [];
	return $tournaments;
}

/**
 * parent event of a tournament in a series
 *
 * @param int $event_id
 * @return array
 */
function mod_tournaments_liveboards_main_event($event_id) {
	$sql = 'SELECT events.event_id, events.identifier, events.event
			, series.category_short AS series_short
		FROM events
		LEFT JOIN categories series
			ON events.series_category_id = series.category_id
		WHERE events.event_id = %d';
	$sql = sprintf($sql, $event_id);
	$event = wrap_db_fetch($sql);
	if (!$event) return [];
	return $event;
}
