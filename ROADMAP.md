# Roadmap

**Now: v0.1** (the free scope in SPEC §6, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** the log table with its caps (`Log`, `Prune`) and the token with its REST route (`Token`, `Rest\TokenRoute`) first, because every integration needs both; then the other checks and the verdict (F2); then comments and registration (F1), the log screen (F3) and Not spam (F4); then one issue per form plugin, which don't depend on each other; then who is never checked (F5), no JavaScript (F6), status (F7) and WP-CLI (F8).

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §6 (in the Pro repo, once v0.1 ships).
