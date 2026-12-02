Crossgrill · robot explorer distance cost · panel: fable, opus, sonnet · same-provider
1. What distance costs — ✅ 3/3: only the number of cells (N_eff = N × share); hours, durability, task term unchanged; «заряд» is the wording in texts.
2. Hard cap — ✅ 3/3: d > range_max → refused at launch with reason and allowed range, before durability is spent.
3. Reference point — ✅ 3/3 after R2 (Sonnet changed): player's cell at launch, Chebyshev; walking there is paid play; «around» launch (d=0) unchanged.
4. Free radius — ✅ 3/3: no penalty up to range_free (~10).
5. Floor share — ⚠️ 2/3: min_share 0.10 (matches owner «вместо 100 — 10»). Minority (Opus): no floor, linear to 0 at cap; floor makes a step at the cap.
6. Curve exponent k — ⚠️ 2/3: none (linear). Minority (Opus): admin knob k default 1.
7. Snapshot share and d into task_settings at launch, missing → 1.0 — ✅ 3/3 (in-flight tasks safe). Chains closed by one active slot — ✅ 3/3.
8. Player sees before launch: distance, «дорога съест X%», «откроет ≈M из N»; result «дорога съела X%» — ✅ 3/3.
vs frozen: contradicted my time-based model (panel: cells only, simpler, in-flight safe); added free radius, snapshot at launch, refuse-before-spend.
Unverified: typical base-to-target distances (no data) → defaults tuned via admin.
Side finding: 6×level hours hardcoded in StartrobotexplorerCommand.php:234 (balance rule) — separate item.
