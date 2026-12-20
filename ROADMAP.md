# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle` (both tables), `SiteRepository`, `SiteValidator`, `Account\Endpoint`, `Account\SitesPage`, `Account\SiteForms`, `Http\NoCache`, the screen's shell with status lines 1 to 3 (F6), and the portal lab with the access matrix for F1 (§12). Milestone 2: `OrderLinks`, `Checkout\SiteChoice` and `Checkout\ClassicField` (F3, classic), `Account\SiteOrdersPage` and `Account\OrderDisplay` (F2), `Privacy` (F7). Milestone 3: `Checkout\BlockIntegration` and `assets/checkout-block.js` (F3, block); §15 questions 2 and 3 are settled here. Milestone 4: `Admin\OrderScreen` (F4) and `Emails\EmailLine` (F5); §15 question 4. Milestone 5: `Jobs\RepairJob` (F6), `Cli`, Copy diagnostics, Site Health, the multisite suite (F6). §15 question 1 (hook names) is checked in each milestone for the hooks it uses.

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
