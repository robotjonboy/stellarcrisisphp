<?php
function killSeries($vars)
{
	$empire = $vars['empire_data'];
	
	standardHeader('Kill Series', $empire);
?>
<div class=pageTitle>Kill a Series</div>
<?php authHiddenFields($vars['name']); ?>
<input type=hidden name="section" value="admin">
<input type=hidden name="page" value="killSeries">
<?php
	echo drawButtons($empire).serverTime().onlinePlayers().empireMissive($empire);
?>
<img class=spacerule src="images/spacerule.jpg">
<div style="text-align: center;">
	<select name="seriesToKill">
		<option value=0>Kill series...
<?php
	$fields = array();
	$fields[] = 'series.id';
	$fields[] = 'series.name';
	$fields[] = 'COUNT(DISTINCT games.id) AS game_count';
	$fields[] = 'COUNT(DISTINCT players.id) AS player_count';

	// LEFT JOINs so empty series (no games / no players) still appear in the list.
	$tables = 'series LEFT JOIN games ON series.id = games.series_id LEFT JOIN players ON games.id = players.game_id';
	$select = sc_query('SELECT '.implode(',', $fields).' FROM '.$tables.' GROUP BY series.id, series.name ORDER BY series.name');
	while ($series = sc_fetch_assoc($select))
		echo '<option value="'.$series['id'].'">'.$series['name'].' ('.$series['game_count'].' game'.($series['game_count'] != 1 ? 's' : '').
			 ', '.$series['player_count'].' player'.($series['player_count'] != 1 ? 's' : '').')';
?>
	</select>
</div>
<div style="text-align: center; margin-top: 10pt;">
	<input type=submit name="killSeries" value="Kill">
	<input type=submit name="cancel" value="Cancel">
</div>
<?php
	footer();
}

#----------------------------------------------------------------------------------------------------------------------#

function killSeries_processing($vars)
{
	if (isset($vars['cancel']))
		{
		sendEmpireMessage($vars['empire_data'], 'Kill series cancelled.');
		return mainPage_admin($vars);
		}
		
	if (isset($vars['killSeries']))
		{
		$series = getSeries($vars['seriesToKill']);

		// Inform the players their games have been killed.
		$tables = 'players INNER JOIN empires ON players.name = empires.name';

		$conditions = array();
		$conditions[] = 'players.series_id = '.$series['id'];
		$conditions[] = 'players.name <> "'.$vars['name'].'"'; // The admin may be in some games and is informed later on. Skip him.
			
		$select = sc_query('SELECT DISTINCT empires.* FROM '.$tables.' WHERE '.implode(' AND ', $conditions));
		while ($empire = sc_fetch_assoc($select))
			sendEmpireMessage($empire, '<span class=red>'.$series['name'].'</span> has been killed.');
			
		// Cleanup. MariaDB rejects the old "DELETE table.* FROM ..." join syntax.
		$series_id = (int)$series['id'];

		sc_query('DELETE FROM messages WHERE player_id IN (SELECT id FROM players WHERE series_id = '.$series_id.')');
		sc_query('DELETE FROM scouting_reports WHERE player_id IN (SELECT id FROM players WHERE series_id = '.$series_id.')');
		sc_query('DELETE FROM bridier WHERE game_id IN (SELECT id FROM games WHERE series_id = '.$series_id.')');
		sc_query('DELETE FROM history WHERE game_id IN (SELECT id FROM games WHERE series_id = '.$series_id.')');
		sc_query('DELETE FROM game_ship_type_options WHERE game_id IN (SELECT id FROM games WHERE series_id = '.$series_id.')');

		sc_query('DELETE FROM diplomacies WHERE series_id = '.$series_id);
		sc_query('DELETE FROM explored WHERE series_id = '.$series_id);
		sc_query('DELETE FROM fleets WHERE series_id = '.$series_id);
		sc_query('DELETE FROM games WHERE series_id = '.$series_id);
		sc_query('DELETE FROM invitations WHERE series_id = '.$series_id);
		sc_query('DELETE FROM players WHERE series_id = '.$series_id);
		sc_query('DELETE FROM ships WHERE series_id = '.$series_id);
		sc_query('DELETE FROM systems WHERE series_id = '.$series_id);
		sc_query('DELETE FROM series_ship_type_options WHERE series_id = '.$series_id);

		sc_query('DELETE FROM series WHERE id = '.$series_id);

		sendEmpireMessage($vars['empire_data'], '<span class=red>'.$series['name'].'</span> has been killed.');
		return mainPage_admin($vars);
		}

	sendEmpireMessage($vars['empire_data'], 'Invalid action.');
	return mainPage_admin($vars);
}
?>
