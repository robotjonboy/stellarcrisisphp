-- Initial tech development picks (series parameter + player spent counter)
-- See docs/design-initial-tech-picks.md
--
-- Apply after deploying PHP that uses these columns.
-- Then run utility/backfill_tech_picks_spent.php BEFORE setting Mad Scientist picks
-- (that script also sets Mad Scientist initial_tech_picks = 4).
-- Do not un-halt Mad Scientist until both steps complete.

ALTER TABLE series
  ADD COLUMN initial_tech_picks smallint(6) NOT NULL DEFAULT 1 AFTER initial_tech;

ALTER TABLE players
  ADD COLUMN tech_picks_spent smallint(6) NOT NULL DEFAULT 0 AFTER tech_level;
