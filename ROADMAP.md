# Roadmap

**Now: v0.1, then v0.2.**

**v0.1** (the free scope in SPEC §6, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** the log table with its caps (`Log`, `Prune`) and the token with its REST route (`Token`, `Rest\TokenRoute`) first, because every integration needs both; then the other checks and the verdict (F2); then comments and registration (F1), the log screen (F3) and Not spam (F4); then one issue per form plugin, which don't depend on each other; then who is never checked (F5), no JavaScript (F6), status (F7) and WP-CLI (F8).

**v0.2** (SPEC §12: more forms F9, the admin note F10). Mike, 2026-12-25: v0.2 issues do not wait for the v0.1 release.

**v0.2 build order:** the two form integrations (F9, Caldera Forms and Theme My Login) first, one issue each; they depend only on the v0.1 pieces they share (`Log`, `Token`, `Verdict`, `Release`, the form switch), so each can start once those exist. Then the admin note (F10): `AdminNote`, the Settings switch, then the cache test.

**Next:** feedback from the first users, then the rest of the **later** rows (Gravity Forms, Elementor Forms and Divi form, once Mike decides; see the v0.2 PR), then the Pro candidates in SPEC §6 (in the Pro repo, once v0.1 ships).
