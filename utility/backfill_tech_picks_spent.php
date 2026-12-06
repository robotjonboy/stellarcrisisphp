<?php
/**
 * Backfill players.tech_picks_spent, then set Mad Scientist initial_tech_picks = 4.
 *
 * Run AFTER upgrade_initial_tech_picks.sql and PHP deploy.
 * Run BEFORE un-halting Mad Scientist.
 *
 * Usage (from repo root or this directory):
 *   php utility/backfill_tech_picks_spent.php
 *
 * See docs/design-initial-tech-picks.md
 */

$root = dirname(__DIR__);
chdir($root);
require $root.'/server.php';
require $root.'/sql.php';
require $root.'/sc3.php';

function sc_starting_developed_count($series)
{
	$techs = sc3StartingTechs($series);
	return count(array_filter(explode(' ', trim($techs))));
}

$updated = 0;
$select = sc_query('SELECT id, series_id, techs, tech_picks_spent FROM players WHERE team >= 0');
while ($player = $select->fetch_assoc())
{
	$series = getSeries((int)$player['series_id']);
	if (!$series)
		continue;

	$owned = count(array_filter(explode(' ', trim($player['techs']))));
	$starting = sc_starting_developed_count($series);
	$spent = max(0, $owned - $starting);

	if ((int)$player['tech_picks_spent'] === $spent)
		continue;

	sc_query('UPDATE players SET tech_picks_spent = '.(int)$spent.' WHERE id = '.(int)$player['id']);
	$updated++;
}

sc_query("UPDATE series SET initial_tech_picks = 4 WHERE name = 'Mad Scientist'");
$ms = sc_query("SELECT id, name, initial_tech_picks, halted FROM series WHERE name = 'Mad Scientist'");
$ms_row = $ms ? $ms->fetch_assoc() : null;

echo "Backfilled tech_picks_spent on $updated player row(s).\n";
if ($ms_row)
	echo "Mad Scientist id=".$ms_row['id']." initial_tech_picks=".$ms_row['initial_tech_picks']." halted=".$ms_row['halted']." (left halted; un-halt when ready).\n";
else
	echo "No series named Mad Scientist found (initial_tech_picks update affected 0 rows).\n";
