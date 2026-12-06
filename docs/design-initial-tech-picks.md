# Design: Initial Tech Development Picks (Series Parameter)

## Problem

In classic Stellar Crisis v3, tech selections available to a player are:

```
available = floor(sqrt(tech_level)) - devel
```

where `devel` is the number of tech selections **spent** (not the number of techs currently known). Starting **Developed** techs are free and do not consume selections. On join, `devel = 0`, so a player with Initial Tech **16** (Mad Scientist) starts with **4** picks.

PHP currently uses a classic-SC2 shortcut in `techsWaiting()` (`game/game.php`):

```
maximum_tech_count = floor(sqrt(tech_level)) + 3
available = maximum_tech_count - developed_tech_count
```

The hardcoded `+3` assumes every empire starts with exactly three free techs (Attack / Science / Colony). That accidentally matches classic defaults (`initial_tech = 1`, three starters → **1** pick). It fails for series with a different Developed list:

| Series | Initial tech | Developed count | Expected start picks | PHP today |
|--------|--------------|-----------------|----------------------|-----------|
| Classic / most sc2 | 1 | 3 | 1 | 1 |
| Mad Scientist | 16 | 9 | 4 | 0 |

Mad Scientist is live in production; Chasmys (series designer) reports players should have four developments waiting at game start.

## Goal

Add an explicit series parameter for **how many tech development picks a player has available at join**, default **1**, and wire `techsWaiting()` so:

1. Classic series keep today’s starting behavior (**1** pick).
2. Mad Scientist (and similar bestiary series) can be set to **4** (or any intended value).
3. Later tech-level thresholds still grant additional picks as `floor(sqrt(tech_level))` increases.
4. Spending a pick reduces available count by one; trade-ins do **not** refund a pick.

**Status:** Implemented (schema `upgrade_initial_tech_picks.sql`, runtime in `techsWaiting()` / tech / join paths, forms + series detail, `utility/backfill_tech_picks_spent.php`). Un-halt Mad Scientist manually after production backfill.

## Non-goals

- Do not auto-derive starting picks solely from `floor(sqrt(initial_tech))` in v1 (an explicit series knob is the chosen approach, even though authentic Mad Scientist happens to equal that value).
- Do not change how `initial_tech` itself is assigned at join (before first update → series `initial_tech`; later → highest existing tech level).
- Do not change Restricted / Unrestricted / Barred / trade-in **eligibility** rules beyond how available pick **count** is computed.
- Do not redesign the tech screen UI layout.
- Do not require backfilling historical closed games.
- Do not port unused Pike fields wholesale beyond what this feature needs.

## Terminology

| Term | Meaning |
|------|---------|
| **Tech level** | Player `tech_level`; BR threshold is `floor(sqrt(tech_level))` |
| **Initial tech** | Series `initial_tech` — starting tech level for joins before the first update |
| **Initial tech picks** | New series field — banked tech selections a player should have when they join with the series baseline tech level and have spent none |
| **Developed (status)** | Ship type known at join (series ship-type option) |
| **Developed (owned)** | Techs in the player’s `techs` string |
| **Pick / selection / development** | One spend that adds an Unrestricted or Restricted tech to `techs` |
| **Trade-in** | Forget a restricted tech; does **not** refund a pick |

## Background: original vs PHP

### Pike (`reference/sc.pike`)

- Join: `devel = 0`, `devs =` series Developed list.
- Available: `(int) sqrt(tech) - devel`.
- On develop: `devel++` and append to `devs`.
- On trade-in: remove from `devs`, adjust restricted counters; **`devel` unchanged**.

Chasmys glossary (`reference/ericrobinsonterms.md`): “For every n² points of Tech Level, a player will have n tech selections banked.”

### PHP today

- Join: `techs = sc3StartingTechs($series)` (Developed list, or `Attack Science Colony`).
- Available: `floor(sqrt(tech_level)) + 3 - count(techs)`.
- No spent-pick counter; owned tech count is the only debit.
- Trade-in removes a tech from `techs`, which **increases** computed available picks — incorrect vs Pike.

## Proposed series parameter

| Item | Value |
|------|--------|
| **Name** | `initial_tech_picks` |
| **Table** | `series` |
| **Type** | `smallint` (unsigned intent; store as non-negative integer) |
| **Default** | `1` |
| **Meaning** | Tech development picks available at join when the player’s tech level is the series baseline (`initial_tech`) and they have spent no picks |

Recommended column placement: after `initial_tech` (keeps the two “start of game tech” knobs together).

### Validation

- Integer, minimum **0**, suggested UI maximum **16** (enough for any practical BR band; refuse negatives).
- Independent of `initial_tech`: a series *may* set picks ≠ `floor(sqrt(initial_tech))`. Authentic bestiary Mad Scientist uses both **16** and **4**; default series keep **1.0** and **1**.

### Display / edit surfaces

Wire the field everywhere other series tech knobs already appear:

| Surface | Change |
|---------|--------|
| Admin create / edit / start series | Input next to Initial tech |
| Custom series | Same |
| Series detail (`sc.php` series info) | Show “Initial tech picks: N” |
| Series / game list blurbs | **Do not** show; series detail only |
| Mad Scientist seed / production series row | Set to **4** |

## Proposed runtime formula

Replace the hardcoded `+3` path with a formula that:

1. Honors `initial_tech_picks` at join.
2. Grants extra picks when `floor(sqrt(tech_level))` rises above `floor(sqrt(series.initial_tech))`.
3. Debits only **spent** picks (not “owned tech count”), so trade-ins do not refund picks.

### Player counter

Add `players.tech_picks_spent` (name flexible; Pike’s `devel`):

| Item | Value |
|------|--------|
| **Default at join** | `0` |
| **On successful develop** | Increment by 1 |
| **On trade-in** | Unchanged |

### Availability

```
baseline = floor(sqrt(series.initial_tech))
current  = floor(sqrt(player.tech_level))
available = current - baseline + series.initial_tech_picks - player.tech_picks_spent
available = max(0, available)
```

Then keep the existing cap against how many techs are still developable (`sc3DevelopableTechs` / classic undeveloped count):

```
return min(available, undeveloped_tech_count)
```

Retain the existing guard: if `tech_level < 1`, return `0`.

### Why this matches the cases we care about

| Situation | Result |
|-----------|--------|
| Classic join (`initial_tech=1`, picks=1, spent=0) | `1 - 1 + 1 - 0 = 1` |
| Mad Scientist join (`16`, picks=4, spent=0) | `4 - 4 + 4 - 0 = 4` |
| Classic after one develop at TL 1 | `0` |
| TL crosses next square (e.g. 1→4) with one spent | `+1` net waiting (same idea as today) |
| Late joiner at TL 25 in Mad Scientist | `5 - 4 + 4 - 0 = 5` (same as Pike `floor(sqrt(25)) - 0`) |
| Trade-in | spent unchanged → picks unchanged |

When `initial_tech_picks == floor(sqrt(initial_tech))`, the formula collapses to the authentic Pike rule:

```
available = floor(sqrt(tech_level)) - tech_picks_spent
```

The series parameter remains useful as an explicit override and as documentation for series authors who should not have to reverse-engineer the `+3` hack.

### Rejected simpler variant (owned-count only)

Replacing `+3` with `starting_developed_count + initial_tech_picks - floor(sqrt(initial_tech))` and still subtracting `count(techs)` avoids a player column, but:

- Trade-ins inflate available picks (wrong; Mad Scientist allows **9** trade-ins).
- Starting Developed count must be recomputed carefully for sc2 vs sc3.

A spent counter is a small schema addition and is the Pike model; prefer it in the same change as the series parameter.

## Join / update behavior

1. **Join (`makemap.php` / player insert)**  
   - Set `tech_picks_spent = 0`.  
   - Starting `techs` unchanged (`sc3StartingTechs` / classic three).  
   - Do not pre-spend picks for Developed techs.

2. **Develop (`tech.php` processing)**  
   - Require `techsWaiting() > 0`.  
   - Append tech; if Restricted, bump restricted counter as today.  
   - Increment `tech_picks_spent`.

3. **Trade-in**  
   - Remove tech / adjust restricted counters as today.  
   - Do **not** change `tech_picks_spent`.

4. **Update missive** (`update.php` “developments waiting”)  
   - Continue to call `techsWaiting()` (or equivalent) so messaging follows the new count.

5. **In-progress / halted games**  
   - Production **Mad Scientist** was **halted** when the wrong starting-pick behavior was noticed, so maintenance can run without players joining or developing mid-fix.  
   - After deploying the new columns, existing players have `tech_picks_spent = 0` unless backfilled.  
   - **Ordered data fix (required sequence):**  
     1. **Spent-count backfill first** — for each living player, set  
        `tech_picks_spent = max(0, count(owned techs) - count(series Developed at join semantics))`  
        using current series Developed list (sc3 options) or `3` for classic Attack/Science/Colony.  
     2. **Then** set Mad Scientist’s `initial_tech_picks = 4`.  
   - Doing picks=`4` before backfill would briefly (or permanently, if backfill were skipped) treat every existing player as having spent nothing and grant a full fresh bank on top of any techs they already chose under the old formula.  
   - Odd edge cases (manual DB tech edits, partial develops) may still need a one-off fix.  
   - Resume / un-halt Mad Scientist only after both steps and the code deploy are done.

## Schema / migration sketch

```sql
ALTER TABLE series
  ADD COLUMN initial_tech_picks smallint(6) NOT NULL DEFAULT 1
  AFTER initial_tech;

ALTER TABLE players
  ADD COLUMN tech_picks_spent smallint(6) NOT NULL DEFAULT 0
  AFTER tech_level;  -- exact position flexible
```

Also update `sc.sql` / `create_database.php` / `utility/cjp_create_tables.php` for greenfield installs, plus `readme.md` upgrade notes if that file tracks ALTERs.

Production follow-up (data, not code design), with the series already halted:

1. Deploy schema + code.
2. Backfill `tech_picks_spent` for existing players (Mad Scientist and any other live games that need it).
3. Then:

```sql
UPDATE series SET initial_tech_picks = 4
WHERE name = 'Mad Scientist';
```

4. Un-halt Mad Scientist when ready for play.

(Bestiary also lists “Mad Scientist II”; that name is not used in production.)

## UI copy / help text (suggested)

> **Initial tech picks:** How many technology developments a player may choose when joining at this series’ initial tech level. Default 1. Mad Scientist uses 4 (Initial tech 16 → BR 4). Extra picks unlock as tech level crosses later perfect squares (4, 9, 16, …), minus picks already spent. Starting Developed techs do not consume these picks.

## Implementation plan (when coding)

1. Migration: add `series.initial_tech_picks`, `players.tech_picks_spent`; defaults **1** / **0**.
2. Persist field in create / edit / custom / start series paths (`sc3.php` helpers and admin/custom forms).
3. Show on series detail.
4. Rewrite `techsWaiting()` to the formula above; pass series into all callers that lack `series_data` if needed.
5. Increment `tech_picks_spent` on develop; leave unchanged on trade-in.
6. Initialize `tech_picks_spent = 0` on join.
7. While Mad Scientist remains halted: backfill `tech_picks_spent` first; then set series `initial_tech_picks = 4`; then un-halt when ready.
8. Smoke-test: classic series still shows 1 waiting at join; Mad Scientist shows 4; developing decrements; crossing a BR threshold increments; trade-in does not increment waiting.

## Test cases

| # | Setup | Expect |
|---|--------|--------|
| 1 | New classic series defaults | `initial_tech_picks = 1`; join → 1 waiting |
| 2 | Mad Scientist `initial_tech=16`, picks=4, 9 Developed | Join → 4 waiting; Developed listed; Restricted undeveloped offered per caps |
| 3 | Develop one Unrestricted/Restricted | Waiting 3; `tech_picks_spent = 1` |
| 4 | Trade in one Restricted with picks remaining | Owned list shorter; waiting **unchanged** |
| 5 | Tech level rises so `floor(sqrt(TL))` increases by 1 | Waiting +1 |
| 6 | Late join after others at higher TL | Waiting = `floor(sqrt(join_TL)) - floor(sqrt(initial_tech)) + picks` |
| 7 | `tech_level < 1` | 0 waiting |
| 8 | No undeveloped techs left | 0 waiting even if formula > 0 |

## Open questions

None currently.

Resolved:

- Production series name is **`Mad Scientist`** (not “Mad Scientist II”).
- **Spent-count backfill runs first**, then set `initial_tech_picks = 4`. Series is already **halted** in production for this fix window; un-halt after deploy + both data steps.
- **Display:** show `initial_tech_picks` on **series detail only**, not on series/game list summaries.

## References

- `reference/sc.pike` — `devel` / `sqrt(tech)` available-pick logic; join sets `devel = 0`
- `reference/ericrobinsonterms.md` — Initial Tech / Developed Techs / trade-in definitions
- `reference/chasmysbestiaryv3.md` — Mad Scientist: Initial Tech 16, Developed At Bu Ca Co Do Sa Sc Tf Tr
- `game/game.php` — `techsWaiting()`
- `game/tech.php` — develop / trade-in processing
- `game/makemap.php` — join tech level and starting `techs`
- `docs/design-sc3-remaining-features.md` — broader sc3 series-knob context
