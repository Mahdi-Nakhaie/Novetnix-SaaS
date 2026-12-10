import pathlib
import re
import sqlite3
import unittest

ROOT = pathlib.Path(__file__).resolve().parent.parent
GAMIFICATION = (ROOT / "src/gamification.php").read_text(encoding="utf-8")
VIEWS = (ROOT / "src/gamification_views.php").read_text(encoding="utf-8")
NOTIFICATIONS = (ROOT / "src/notifications.php").read_text(encoding="utf-8")
PANEL_VIEWS = (ROOT / "src/views.php").read_text(encoding="utf-8")
APP = (ROOT / "src/app.php").read_text(encoding="utf-8")
SKILL = (ROOT / "src/skill_profile.php").read_text(encoding="utf-8")
LEARNING = (ROOT / "src/learning_projects.php").read_text(encoding="utf-8")
AUTH = (ROOT / "src/auth.php").read_text(encoding="utf-8")
PANEL_JS = (ROOT / "public/assets/panel.js").read_text(encoding="utf-8")
PANEL_CSS = (ROOT / "public/assets/panel.css").read_text(encoding="utf-8")
ICONS = (ROOT / "src/icons.php").read_text(encoding="utf-8")
SQLITE_SCHEMA = (ROOT / "database/schema.sqlite.sql").read_text(encoding="utf-8")
MYSQL_SCHEMA = (ROOT / "database/schema.mysql.sql").read_text(encoding="utf-8")
SQLITE_MIGRATION = (ROOT / "database/migrations/029_gamification.sqlite.sql").read_text(encoding="utf-8")
MYSQL_MIGRATION = (ROOT / "database/migrations/029_gamification.mysql.sql").read_text(encoding="utf-8")
CONNECTION = (ROOT / "database/connection.php").read_text(encoding="utf-8")
ROUTER = (ROOT / "src/router.php").read_text(encoding="utf-8")


def body(source, name):
    start = source.index(f"function {name}(")
    end = source.find("\nfunction ", start + 1)
    return source[start:end if end != -1 else None]


def catalogue():
    """The PHP catalogue, read as text: the tests do not re-declare it."""
    block = GAMIFICATION[GAMIFICATION.index("const ACHIEVEMENTS = ["):]
    block = block[: block.index("\n];") + 3]
    rows = re.findall(r"\[\s*'key'=>'([^']+)'.*?'xp'=>(\d+).*?'metric'=>'([^']+)'.*?'goal'=>(\d+)", block)
    return [{"key": k, "xp": int(xp), "metric": m, "goal": int(goal)} for k, xp, m, goal in rows]


def catalogue_copy():
    """Key, description and criterion, read from the PHP catalogue."""
    block = GAMIFICATION[GAMIFICATION.index("const ACHIEVEMENTS = ["):]
    block = block[: block.index("\n];") + 3]
    return re.findall(
        r"'key'=>'([^']+)','title'=>'([^']*)','description'=>'([^']*)','criteria'=>'([^']*)'",
        block,
    )


class AchievementCatalogueTest(unittest.TestCase):
    def test_catalogue_has_at_least_eighteen_real_achievements(self):
        rows = catalogue()
        self.assertGreaterEqual(len(rows), 18)
        self.assertEqual(len({row["key"] for row in rows}), len(rows))

    def test_every_reward_is_positive_and_every_goal_reachable(self):
        for row in catalogue():
            self.assertGreater(row["xp"], 0, row["key"])
            self.assertGreaterEqual(row["goal"], 1, row["key"])

    def test_every_metric_is_reported_by_the_metrics_function(self):
        metrics = body(GAMIFICATION, "learner_achievement_metrics")
        reported = set(re.findall(r"'([a-z_]+)'\s*=>", metrics))
        for row in catalogue():
            self.assertIn(row["metric"], reported, row["metric"])

    def test_the_unmeasurable_achievement_is_not_listed(self):
        # The brief allows "independent coder" only when a valid criterion
        # exists; this platform has none, so it is not shipped as a card and is
        # not explained away in the page copy either.
        self.assertNotIn("independent", GAMIFICATION)
        self.assertNotIn("کدنویس مستقل", VIEWS)

    def test_achievement_keys_are_stable_slugs(self):
        for row in catalogue():
            self.assertRegex(row["key"], r"^[a-z0-9]+(-[a-z0-9]+)*$")

    def test_every_card_names_its_condition_as_a_completion_criterion(self):
        card = body(VIEWS, "gamification_card")
        self.assertIn('class="gm-card__criteria-label">معیار تکمیل<', card)
        # The old label is gone from the card and from the page's own copy.
        self.assertNotIn(">شرط<", VIEWS)
        self.assertNotIn("تکمیل شرط", VIEWS)

    def test_description_motivates_and_criterion_measures(self):
        rows = catalogue_copy()
        self.assertGreaterEqual(len(rows), 18)
        for key, _title, description, criteria in rows:
            # Each card must carry two different pieces of information, so a
            # reader does not get the same sentence twice.
            self.assertNotEqual(description.strip(), criteria.strip(), key)
            self.assertNotIn(criteria.strip(" ."), description, key)
            # A measurable criterion always states a number or a window.
            self.assertRegex(criteria, r"[۰-۹0-9]", key)


class ExperienceComesFromStoredRowsTest(unittest.TestCase):
    def test_total_xp_is_the_ledger_sum(self):
        self.assertIn("FROM xp_transactions", body(GAMIFICATION, "learner_xp"))
        self.assertIn("SUM(amount)", body(GAMIFICATION, "learner_xp"))

    def test_learning_project_total_delegates_to_the_ledger(self):
        self.assertIn("return learner_xp($userId);", body(LEARNING, "lp_xp"))

    def test_skill_profile_level_reads_the_ledger(self):
        function = body(SKILL, "skill_profile_for")
        self.assertIn("learner_xp($userId)", function)

    def test_project_completion_writes_the_ledger_in_its_transaction(self):
        function = body(LEARNING, "lp_grant")
        self.assertIn("INSERT INTO project_completions", function)
        self.assertIn("learner_xp_award($userId,'project'", function)

    def test_ledger_award_is_idempotent_in_both_drivers(self):
        function = body(GAMIFICATION, "learner_xp_award")
        self.assertIn("INSERT IGNORE", function)
        self.assertIn("INSERT OR IGNORE", function)

    def test_no_view_computes_a_level(self):
        for source in (VIEWS, NOTIFICATIONS):
            self.assertNotIn("SKILL_LEVELS", source)
            self.assertNotIn("skill_level(", source)


class ClaimSecurityTest(unittest.TestCase):
    def test_claim_rechecks_the_condition_inside_the_transaction(self):
        function = body(GAMIFICATION, "achievement_claim")
        self.assertLess(function.index("beginTransaction"), function.index("learner_achievement_metrics"))
        self.assertLess(function.index("learner_achievement_metrics"), function.index("INSERT INTO user_achievements"))
        # The final commit is the one after the insert: the early "already
        # claimed" answer closes its own transaction and never writes.
        self.assertGreater(function.rindex("$pdo->commit();"), function.index("INSERT INTO user_achievements"))
        self.assertIn("$state['complete']", function)

    def test_claim_is_serialised_per_learner(self):
        function = body(GAMIFICATION, "achievement_claim")
        self.assertIn("FOR UPDATE", function)
        self.assertIn("UPDATE users SET id=id", function)

    def test_reward_comes_from_the_catalogue_not_the_request(self):
        function = body(GAMIFICATION, "achievement_claim")
        self.assertIn("$amount=(int)$definition['xp'];", function)
        self.assertNotIn("$_POST", GAMIFICATION)

    def test_the_endpoint_is_post_only_and_csrf_guarded(self):
        # handle_post() validates the session token before any handler runs.
        handler = APP[APP.index("function handle_post("):]
        claim = handler.index("if ($path==='achievements/claim')")
        self.assertLess(handler.index("validate_csrf();"), claim)
        # A GET must never reach the claim; only the POST dispatcher names it.
        self.assertNotIn("achievements/claim", ROUTER)

    def test_the_endpoint_names_only_the_achievement_key(self):
        handler = APP[APP.index("if ($path==='achievements/claim')"):]
        handler = handler[: handler.index("notifications/read")]
        self.assertNotIn("_POST['xp']", handler)
        self.assertIn("$_POST['key']", handler)

    def test_claim_is_rate_limited(self):
        self.assertIn("achievement_rate", APP)
        self.assertIn("429", APP[APP.index("if ($path==='achievements/claim')"):])

    def test_account_deletion_removes_gamification_rows(self):
        self.assertIn("'xp_transactions','user_achievements','notification_reads'", AUTH)


class SchemaTest(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(":memory:")
        self.db.execute("PRAGMA foreign_keys=ON")
        self.db.executescript(SQLITE_SCHEMA)
        self.db.execute("INSERT INTO users(phone,name) VALUES('09120000001','الف')")

    def tearDown(self):
        self.db.close()

    def test_both_engines_declare_the_same_tables(self):
        tables = lambda schema: set(re.findall(r"CREATE TABLE IF NOT EXISTS (\w+)", schema))
        self.assertEqual(tables(SQLITE_SCHEMA), tables(MYSQL_SCHEMA))
        self.assertTrue({"xp_transactions", "user_achievements", "notification_reads"} <= tables(SQLITE_SCHEMA))

    def test_one_achievement_and_one_award_per_learner(self):
        self.db.execute("INSERT INTO user_achievements(user_id,achievement_key,xp_awarded) VALUES (1,'first-spark',30)")
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute("INSERT INTO user_achievements(user_id,achievement_key,xp_awarded) VALUES (1,'first-spark',30)")
        self.db.execute("INSERT INTO xp_transactions(user_id,source,source_key,amount) VALUES (1,'achievement','first-spark',30)")
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute("INSERT INTO xp_transactions(user_id,source,source_key,amount) VALUES (1,'achievement','first-spark',30)")

    def test_ledger_rejects_a_nonpositive_award(self):
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute("INSERT INTO xp_transactions(user_id,source,source_key,amount) VALUES (1,'project','k',0)")

    def test_migration_backfills_the_ledger_once(self):
        self.db.execute("INSERT INTO projects(user_id,catalog_index) VALUES (1,100)")
        self.db.execute("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json) VALUES (1,'r',1,'main.py','{}')")
        self.db.execute("INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp) VALUES (1,'grades',1,1,1,'h','v',80)")
        self.db.executescript(SQLITE_MIGRATION)
        self.db.executescript(SQLITE_MIGRATION)
        rows = self.db.execute("SELECT source,source_key,amount,created_at FROM xp_transactions").fetchall()
        self.assertEqual(rows, [("project", "grades", 80, self.db.execute("SELECT completed_at FROM project_completions").fetchone()[0])])

    def test_the_runtime_backfill_matches_the_migration(self):
        self.assertIn("INSERT OR IGNORE INTO xp_transactions", CONNECTION)
        self.assertIn("INSERT IGNORE INTO xp_transactions", MYSQL_MIGRATION)
        self.assertIn("from project_completions", CONNECTION.lower())

    def test_notification_reads_only_cover_comments(self):
        # Messages and support replies already own a read_at column; duplicating
        # their read state here would be a second source of truth.
        self.assertIn("kind TEXT NOT NULL CHECK(kind='comment')", SQLITE_SCHEMA)
        self.assertIn("kind VARCHAR(16) NOT NULL", MYSQL_SCHEMA)
        self.assertIn("kind='comment'", MYSQL_MIGRATION)


class HeaderTest(unittest.TestCase):
    def test_header_shows_level_xp_and_bell_without_dropping_anything(self):
        header = PANEL_VIEWS[PANEL_VIEWS.index("function panel_nav("):]
        header = header[: header.index("function panel_partial_request")]
        for needle in (
            "'pn-top-link'",
            "gamification_header_controls($me)",
            'class="pn-account"',
            "مشاهدهٔ سایت",
        ):
            self.assertIn(needle, header)
        # The new controls sit between the site link and the account block.
        self.assertLess(header.index("gamification_header_controls($me)"), header.index('class="pn-account"'))
        self.assertLess(header.index("'pn-top-link'"), header.index("gamification_header_controls($me)"))

    def test_the_nav_entry_names_the_pages(self):
        self.assertIn("'dashboard/gamification'=>'دستاوردهای من'", PANEL_VIEWS)
        self.assertIn("'dashboard/gamification/progress'=>'پیشرفت من'", PANEL_VIEWS)
        self.assertIn("gamification_page((int)$me['id']);", PANEL_VIEWS)
        self.assertIn("gamification_progress_page((int)$me['id']);", PANEL_VIEWS)

    def test_every_control_has_an_accessible_name(self):
        controls = body(VIEWS, "gamification_header_controls")
        self.assertIn('aria-label="اعلان‌ها', controls)
        self.assertIn('aria-describedby="pn-level-pop"', controls)
        self.assertIn('role="tooltip"', controls)
        self.assertIn("data-pn-level-badge", controls)
        self.assertIn("data-pn-xp-value", controls)

    def test_the_bell_marks_read_through_the_server(self):
        self.assertIn("data-pn-endpoint", body(VIEWS, "gamification_header_controls"))
        self.assertIn("notifications/read", APP)
        self.assertIn("notification_mark_read", NOTIFICATIONS)
        self.assertIn("notification_mark_read($userId", APP)

    def test_every_notification_source_names_the_viewer(self):
        for name in ("notifications_messages", "notifications_support", "notifications_comments"):
            function = body(NOTIFICATIONS, name)
            self.assertIn("$userId", function)
            self.assertRegex(function, r"WHERE[^;]*\$userId|WHERE[^;]*?")


class PageTest(unittest.TestCase):
    def test_every_achievement_renders_condition_xp_and_a_disabled_claim(self):
        card = body(VIEWS, "gamification_card")
        self.assertIn("gm-card__criteria", card)
        self.assertIn("gm-card__xp", card)
        self.assertIn("data-gm-claim", card)
        self.assertIn("($claimable?'':' disabled title=", card)
        # The label never changes; the state is the badge's job.
        self.assertIn(">دریافت XP</button>", card)

    def test_the_two_destinations_are_separate_pages(self):
        # Achievements and progress no longer share one page; each function
        # renders only its own content and the switch links between them.
        achievements = body(VIEWS, "gamification_page")
        progress = body(VIEWS, "gamification_progress_page")
        self.assertIn("gamification_switch('achievements',$summary)", achievements)
        self.assertIn("gamification_switch('progress',$summary)", progress)
        self.assertIn("data-gm-grid", achievements)
        self.assertNotIn("data-gm-grid", progress)
        self.assertIn("gm-figures", progress)
        self.assertNotIn("gm-figures", achievements)
        switch = body(VIEWS, "gamification_switch")
        self.assertIn("url('dashboard/gamification')", switch)
        self.assertIn("url('dashboard/gamification/progress')", switch)
        self.assertIn('aria-current="page"', switch)

    def test_the_page_copy_drops_the_old_heading_block(self):
        # The oversized page title and the per-section headline block are gone;
        # the panel's own heading carries the title now.
        self.assertNotIn("پیشرفت و دستاوردهای من", VIEWS)
        self.assertNotIn("هر قدمی که برای یادگیری برمی‌داری", VIEWS)
        self.assertNotIn("هر نشان، نتیجهٔ یک کار واقعی است", VIEWS)
        self.assertNotIn("gm-section__head", VIEWS)
        self.assertNotIn("panel-heading--display", VIEWS)
        self.assertIn("panel_head('دستاوردهای من'", VIEWS)
        self.assertIn("panel_head('پیشرفت من'", VIEWS)

    def test_each_reward_is_claimed_once(self):
        # The rule is enforced by the server, so repeating it as a footnote on
        # the page was only noise; the claim endpoint still refuses a repeat.
        self.assertNotIn("دستاوردها یک‌بار پاداش می‌دهند.", VIEWS)
        self.assertIn("already", PANEL_JS)

    def test_the_achievements_page_carries_only_its_title(self):
        self.assertNotIn("معیار تکمیل هر دستاورد در سرور بررسی می‌شود", VIEWS)
        self.assertIn("panel_head('دستاوردهای من','','panel-heading--gm')", VIEWS)

    def test_the_switch_links_do_not_repeat_the_figures(self):
        switch = body(VIEWS, "gamification_switch")
        self.assertNotIn("data-gm-switch-achievements", switch)
        self.assertNotIn("data-gm-switch-xp", switch)
        self.assertNotIn("data-gm-switch-achievements", PANEL_JS)

    def test_the_ready_strip_is_one_sentence_in_a_card(self):
        function = body(VIEWS, "gamification_page")
        self.assertIn("gm-ready__icon", function)
        self.assertIn("gm-ready__copy", function)
        self.assertIn(".gm-ready__copy {", PANEL_CSS)
        self.assertIn("overflow-wrap: anywhere", PANEL_CSS)

    def test_a_chart_without_data_says_so_instead_of_drawing_zeroes(self):
        function = body(VIEWS, "gamification_trend")
        self.assertIn("if ($withData<2)", function)
        self.assertIn("gm-empty", function)

    def test_the_cards_filter_by_status(self):
        for status in ("claimable", "in_progress", "claimed", "locked"):
            self.assertIn(status, VIEWS)
        self.assertIn("applyAchievementFilter", PANEL_JS)

    def test_claim_is_scripted_against_the_response(self):
        self.assertIn("payload.level_up", PANEL_JS)
        self.assertIn("levelUp(", PANEL_JS)
        self.assertIn("toast(", PANEL_JS)

    def test_bars_are_painted_from_data_attributes(self):
        self.assertIn("function paintBars(", PANEL_JS)
        self.assertIn('style.width = value + "%"', PANEL_JS)
        self.assertIn('style.height = value + "%"', PANEL_JS)

    def test_styles_exist_for_both_surfaces(self):
        for selector in (".pn-level__badge", ".pn-xp", ".pn-bell__count", ".pn-notif", ".gm-card", ".gm-figure", ".gm-chart", ".gm-summary", ".pn-toast", ".pn-levelup"):
            self.assertIn(selector, PANEL_CSS, selector)

    def test_the_new_icons_exist(self):
        for icon in ("bell", "snippets", "flame", "book", "shield", "target", "trophy", "layers"):
            self.assertIn(f"'{icon}'=>'", ICONS)

    def test_the_night_owl_is_a_code_icon_not_a_moon(self):
        self.assertIn("'icon'=>'snippets','xp'=>30,'metric'=>'night_owl'", GAMIFICATION)


class TypographyAndHoverTest(unittest.TestCase):
    """The refinement pass: bigger, hierarchical type and a hover that is a
    change of surface rather than a hairline border."""

    def test_the_progress_page_has_its_own_type_scale(self):
        for token in ("--gm-label", "--gm-note", "--gm-body", "--gm-value", "--gm-value-sm"):
            self.assertIn(token, PANEL_CSS, token)
        self.assertIn("font-size: var(--gm-value)", PANEL_CSS)
        self.assertIn(".gm-figure__label { font-size: var(--gm-label)", PANEL_CSS)
        self.assertIn(".gm-figure small { font-size: var(--gm-note)", PANEL_CSS)

    def test_the_page_title_stays_at_the_panel_heading_size(self):
        # The oversized display title was dropped on request: both pages use the
        # panel's own heading, one step below the old display scale.
        self.assertNotIn("panel-heading--display", VIEWS)
        self.assertIn("function panel_head(string $title,string $sub,string $variant='')", PANEL_VIEWS)
        self.assertIn("font-size: clamp(1.4rem, 2.4vw, 1.9rem)", PANEL_CSS)
        self.assertNotIn(".panel-heading--display h1", PANEL_CSS)

    def test_hover_is_a_surface_change_not_a_hairline_border(self):
        hover = PANEL_CSS[PANEL_CSS.index(".gm-card:hover {"):]
        hover = hover[: hover.index("}")]
        self.assertIn("transform: translateY(-4px)", hover)
        self.assertIn("box-shadow: var(--gm-shadow-hover)", hover)
        self.assertNotIn("--pn-line-strong", hover)
        # The tint arrives as a faded layer, so the change is animated.
        self.assertIn("background: var(--gm-hover-bg)", PANEL_CSS)
        self.assertIn(".gm-card:hover::after { opacity: 1; }", PANEL_CSS)
        self.assertIn("--gm-hover-bg:", PANEL_CSS)
        self.assertIn("--gm-shadow-hover:", PANEL_CSS)

    def test_hover_only_applies_where_a_pointer_can_hover(self):
        self.assertIn("@media (hover: hover) and (pointer: fine)", PANEL_CSS)
        # Keyboard focus gets the same surface without the lift.
        self.assertIn(".gm-card:focus-within", PANEL_CSS)

    def test_hover_answers_each_achievement_state(self):
        self.assertIn(".gm-card.is-locked { --gm-accent: var(--pn-muted); --gm-hover-line: var(--pn-line); --gm-hover-bg: var(--pn-line-soft); }", PANEL_CSS)
        self.assertIn(".gm-card.is-in_progress:hover .pn-bar > span", PANEL_CSS)
        self.assertIn(".gm-card.is-claimable:hover .gm-card__xp", PANEL_CSS)
        self.assertIn(".gm-card.is-claimed:hover .gm-card__icon", PANEL_CSS)

    def test_stat_cards_gain_depth_without_changing_the_layout(self):
        figure = PANEL_CSS[PANEL_CSS.index(".gm-figure {"):]
        figure = figure[: figure.index("}")]
        self.assertIn("min-width: 0", figure)
        self.assertIn(".gm-figure:hover", PANEL_CSS)
        self.assertIn(".gm-figure:hover .gm-figure__icon", PANEL_CSS)

    def test_reduced_motion_removes_the_movement_but_keeps_the_state(self):
        block = PANEL_CSS[PANEL_CSS.index("@media (prefers-reduced-motion: reduce)"):]
        for selector in (".gm-card:hover", ".gm-figure:hover", ".gm-figure:hover .gm-figure__icon"):
            self.assertIn(selector, block, selector)
        self.assertIn("transform: none", block)


class ProgressLayoutTest(unittest.TestCase):
    """Every figure box on the progress page is a two-up card with its icon,
    label and text centered; a lone third box takes the whole row instead of
    leaving half of it empty."""

    def setUp(self):
        self.progress = body(VIEWS, "gamification_progress_page")

    def test_the_page_no_longer_explains_where_the_numbers_come_from(self):
        self.assertNotIn("همهٔ اعداد از فعالیت‌های ثبت‌شده در حساب تو خوانده می‌شوند", VIEWS)
        self.assertIn("panel_head('پیشرفت من','','panel-heading--gm')", VIEWS)

    def test_the_figure_boxes_are_two_up(self):
        block = PANEL_CSS[PANEL_CSS.index(".gm-figures {"):]
        block = block[: block.index("}")]
        self.assertIn("grid-template-columns: repeat(2, minmax(0, 1fr))", block)
        self.assertNotIn("repeat(4", block)

    def test_the_figure_box_is_centered_and_smaller(self):
        block = PANEL_CSS[PANEL_CSS.index(".gm-figure {"):]
        block = block[: block.index("}")]
        self.assertIn("justify-items: center", block)
        self.assertIn("text-align: center", block)
        self.assertIn("padding: 1rem 0.9rem", block)
        self.assertIn("--gm-value: clamp(2rem, 2.4vw, 2.5rem)", PANEL_CSS)
        self.assertIn("font-size: var(--gm-value)", PANEL_CSS)

    def test_an_odd_last_box_takes_the_whole_row(self):
        self.assertIn(".gm-figure:last-child:nth-child(odd) { grid-column: 1 / -1; }", PANEL_CSS)
        self.assertIn(".gm-summary__facts div:last-child:nth-child(odd) { grid-column: 1 / -1; }", PANEL_CSS)
        self.assertIn(".gm-panel__facts div:last-child:nth-child(odd) { grid-column: 1 / -1; }", PANEL_CSS)

    def test_both_fact_rows_are_boxed_grids(self):
        for selector in (".gm-summary__facts {", ".gm-panel__facts {"):
            block = PANEL_CSS[PANEL_CSS.index(selector):]
            block = block[: block.index("}")]
            self.assertIn("display: grid", block, selector)
            self.assertIn("repeat(2, minmax(0, 1fr))", block, selector)

    def test_the_other_stat_rows_follow_the_same_rule(self):
        for selector in (".pn-stats {", "body.is-panel:not(.is-admin) .stat-grid {"):
            block = PANEL_CSS[PANEL_CSS.index(selector):]
            block = block[: block.index("}")]
            self.assertIn("repeat(2, minmax(0, 1fr))", block, selector)
        self.assertIn("justify-items: center", PANEL_CSS[PANEL_CSS.index(".stat-card {"):][:200])
        self.assertIn("body.is-panel:not(.is-admin) .profile-summary-stats {", PANEL_CSS)


class ActivityPageTest(unittest.TestCase):
    """Activity and Streak: a column per day that always fits the card, a grid
    of boxes for the breakdown, and type a step larger than the old list."""

    def setUp(self):
        start = PANEL_VIEWS.index("$sub==='activity'")
        self.page = PANEL_VIEWS[start : PANEL_VIEWS.index("$sub==='challenges'", start)]

    def test_every_day_is_a_column(self):
        self.assertIn('class="act-chart"', self.page)
        self.assertIn("class=\"act-plot\"", self.page)
        self.assertIn('act-col__bar', self.page)
        self.assertNotIn("activity-strip", self.page)

    def test_the_column_carries_no_number_above_the_bar(self):
        # The value belongs in the column's tooltip; a row of bare counts over
        # the bars is exactly what the page stopped doing.
        self.assertNotIn("act-col__value", self.page)
        self.assertNotIn(' title="', self.page)

    def test_each_column_opens_its_own_tooltip(self):
        self.assertIn("act-tip", self.page)
        self.assertIn("act-tip__count", self.page)
        self.assertIn("act-tip__day", self.page)
        self.assertIn('role="tooltip"', self.page)
        self.assertIn("data-act-tip", self.page)
        # A tap target has to be a control, not a bare span.
        self.assertIn('class="act-col', self.page)
        self.assertIn('type="button"', self.page)
        self.assertIn("aria-label=", self.page)

    def test_the_tooltip_stays_small_and_lands_on_its_column(self):
        tip = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-tip {"):]
        tip = tip[: tip.index("}")]
        self.assertIn("inline-size: max-content", tip)
        self.assertIn("max-inline-size: 9rem", tip)
        count = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-tip__count {"):]
        count = count[: count.index("}")]
        self.assertIn("font-size: var(--pn-text-body)", count)
        # The card is centred on the bar it describes.
        self.assertIn("getBoundingClientRect", PANEL_JS)
        self.assertIn("anchor.left + anchor.width / 2", PANEL_JS)
        self.assertIn("tip.style.left", PANEL_JS)
        self.assertIn("tip.style.top", PANEL_JS)

    def test_a_tap_opens_the_day_it_lands_on(self):
        body = PANEL_JS[PANEL_JS.index("function initActivityChart"):]
        body = body[: body.index("function initCommunityRows")]
        # Touch never closes the card through a hover-leave or a second click.
        self.assertIn('if (event.pointerType === "touch") return;', body)
        self.assertIn("if (col) show(col);", body)
        self.assertNotIn("else hide();", body)

    def test_the_tooltip_lives_outside_the_scrolling_chart(self):
        # The chart clips its overflow, so a tooltip inside it is invisible.
        self.assertNotIn('class="act-col"><span class="act-col__bar', self.page)
        chart_start = self.page.index('class="act-chart"')
        tip_at = self.page.index('data-act-tip')
        self.assertGreater(tip_at, chart_start)
        self.assertIn('</div></div></div><div class="act-tip"', self.page)
        self.assertIn("data-act-count", self.page)
        self.assertIn("data-act-day", self.page)

    def test_the_axis_uses_the_full_day_name(self):
        self.assertIn("$labels[]=ACTIVITY_LABELS[", self.page)
        self.assertIn('class="act-axis"', self.page)
        self.assertIn('act-col__label', self.page)
        # No two-letter day map is left behind.
        self.assertNotIn("'شنبه'=>'شن'", self.page.replace('\"', "'"))

    def test_the_breakdown_is_boxes_not_rows(self):
        self.assertIn('class="act-kinds"', self.page)
        self.assertIn('act-kind__value', self.page)
        self.assertNotIn("usage-row", self.page)
        self.assertIn("'پروژه فعال'", self.page)
        self.assertIn("'چالش شروع‌شده'", self.page)
        self.assertIn("'مقاله ذخیره‌شده'", self.page)
        self.assertIn("'گفت‌وگوی انجمن'", self.page)

    def test_the_columns_divide_the_row_instead_of_overflowing_it(self):
        plot = PANEL_CSS[PANEL_CSS.index(".act-plot {"):]
        plot = plot[: plot.index("}")]
        self.assertIn("display: flex", plot)
        self.assertIn("gap: clamp(", plot)
        col = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-col {"):]
        col = col[: col.index("}")]
        self.assertIn("flex: 1 1 0", col)
        self.assertIn("min-inline-size: 0", col)

    def test_the_axis_matches_the_plot_track_for_track(self):
        axis = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-axis {"):]
        axis = axis[: axis.index("}")]
        self.assertIn("display: flex", axis)
        self.assertIn("gap: clamp(", axis)
        label = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-col__label {"):]
        label = label[: label.index("}")]
        self.assertIn("flex: 1 1 0", label)
        self.assertIn("text-align: center", label)

    def test_the_streak_rules_sit_two_pixels_below_body_size(self):
        # style.css sizes .check-list li itself, so the panel rule has to reach
        # the item or the size never changes. Body is 20px; this one is 18px.
        rules = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-rules li {"):]
        rules = rules[: rules.index("}")]
        self.assertIn("font-size: var(--pn-text-small)", rules)
        self.assertNotIn("font-size: var(--pn-text-body)", rules)

    def test_the_bar_height_is_the_data(self):
        # No full-height rail: a quiet day has to look quiet.
        self.assertNotIn(".act-col::before", PANEL_CSS)
        bar = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-col__bar {"):]
        bar = bar[: bar.index("}")]
        self.assertIn("min-block-size: 0", bar)
        value = PANEL_CSS[PANEL_CSS.index(".act-col.has-value .act-col__bar {"):]
        value = value[: value.index("}")]
        self.assertIn("min-block-size: 10px", value)

    def test_the_phone_chart_scrolls_inside_its_own_box(self):
        self.assertIn("act-track", self.page)
        chart = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-chart {"):]
        chart = chart[: chart.index("}")]
        self.assertIn("overflow-x: auto", chart)
        self.assertIn("max-inline-size: 100%", chart)
        phone = PANEL_CSS[PANEL_CSS.index("@media (max-width: 760px) {\n  /* A day needs room"):]
        phone = phone[: phone.index("\n}\n")]
        self.assertIn("inline-size: max-content", phone)
        self.assertIn("flex: 0 0 5.25rem", phone)
        self.assertIn("gap: 0.9rem", phone)
        self.assertNotIn("padding-block-start", phone)

    def test_the_tooltip_is_a_styled_card_not_a_browser_title(self):
        tip = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-tip {"):]
        tip = tip[: tip.index("}")]
        # A fixed layer escapes the scroller's clip; anything in flow is cut.
        self.assertIn("position: fixed", tip)
        self.assertIn("z-index: 95", tip)
        # Physical coordinates only: a logical inset flips under RTL, leaves
        # both edges set, and the card stretches across the screen.
        self.assertIn("left: 0;", tip)
        self.assertIn("top: 0;", tip)
        self.assertNotIn("inset-inline-start", tip)
        self.assertNotIn("inset-block-start", tip)
        self.assertIn("border-radius", tip)
        self.assertIn("box-shadow", tip)
        self.assertIn("opacity: 0", tip)
        self.assertIn("body.is-panel:not(.is-admin) .act-tip.is-on", PANEL_CSS)
        self.assertIn("is-below", PANEL_CSS)
        self.assertIn("initActivityChart", PANEL_JS)
        self.assertIn("getBoundingClientRect", PANEL_JS)
        self.assertIn("aria-hidden", PANEL_JS)

    def test_the_bars_are_easy_to_see(self):
        bar = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .act-col__bar {"):]
        bar = bar[: bar.index("}")]
        self.assertIn("max-inline-size: 54px", bar)
        value = PANEL_CSS[PANEL_CSS.index(".act-col.has-value .act-col__bar {"):]
        value = value[: value.index("}")]
        self.assertIn("min-block-size: 10px", value)
        self.assertIn("box-shadow", PANEL_CSS[PANEL_CSS.index(".act-col.has-value .act-col__bar {"):][:600])

    def test_the_breakdown_boxes_are_two_up(self):
        kinds = PANEL_CSS[PANEL_CSS.index(".act-kinds {"):]
        kinds = kinds[: kinds.index("}")]
        self.assertIn("repeat(2, minmax(0, 1fr))", kinds)

    def test_the_activity_type_is_larger_than_the_old_list(self):
        for token in ("--pn-text-head", "--pn-text-plate", "--pn-text-small"):
            self.assertIn(f"font-size: var({token})", PANEL_CSS)

    def test_the_progress_charts_never_ask_for_a_minimum_column(self):
        chart = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .gm-chart {"):]
        chart = chart[: chart.index("}")]
        self.assertIn("overflow-x: clip", chart)
        col = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .gm-chart__col {"):]
        col = col[: col.index("}")]
        self.assertIn("flex: 1 1 0", col)
        self.assertIn("min-width: 0", col)
        self.assertNotIn("min-width: 26px", PANEL_CSS)

    def test_the_axis_carries_a_short_label_when_one_is_given(self):
        self.assertIn("$point['short'] ?? $point['label']", VIEWS)
        self.assertIn("'short'=>fa($jd)", GAMIFICATION)

    def test_the_phone_bar_carries_the_short_section_name(self):
        self.assertIn("panel_section_short($current)", PANEL_VIEWS)
        self.assertIn('class="pn-crumb__short"', PANEL_VIEWS)
        self.assertIn('class="pn-crumb__full"', PANEL_VIEWS)
        self.assertIn("pn-crumb__short", PANEL_JS)
        self.assertIn(".pn-crumb__full { display: none; }", PANEL_CSS)
        self.assertIn(".pn-crumb__short { display: block; }", PANEL_CSS)
        short = PANEL_VIEWS[PANEL_VIEWS.index("function panel_section_short"):]
        short = short[: short.index("\n}")]
        self.assertIn("mb_strlen($label)<=16", short)

    def test_the_top_bar_never_pushes_past_its_edge(self):
        top = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .panel-top {"):]
        top = top[: top.index("}")]
        self.assertIn("min-inline-size: 0", top)
        crumb = PANEL_CSS[PANEL_CSS.index(".pn-crumb {"):]
        crumb = crumb[: crumb.index("}")]
        self.assertIn("flex: 1 1 auto", crumb)
        self.assertIn("min-width: 0", crumb)

    def test_the_top_bar_never_clips_its_own_popovers(self):
        # The bell sheet and the level popover are descendants of the bar. A
        # clip here made them open and then disappear under the page, which is
        # exactly what "the messages go under the background" looked like.
        top = PANEL_CSS[PANEL_CSS.index("body.is-panel:not(.is-admin) .panel-top {"):]
        top = top[: top.index("}")]
        self.assertNotIn("overflow: hidden", top)
        self.assertNotIn("overflow: clip", top)
        self.assertIn("overflow: visible", top)
        for selector in (".pn-notif {", ".pn-level__pop {"):
            block = PANEL_CSS[PANEL_CSS.index(selector):]
            block = block[: block.index("}")]
            self.assertIn("position: absolute", block)
            self.assertIn("z-index: 45", block)

    def test_the_drawer_is_pinned_to_the_physical_right_edge(self):
        block = PANEL_CSS[PANEL_CSS.index("The panel never widens the screen"):]
        self.assertIn("right: 0", block)
        self.assertIn("left: auto", block)
        self.assertIn("margin: 0;", block)
        self.assertIn("html { overflow-x: clip; }", block)


class PhoneWidthTest(unittest.TestCase):
    """The panel is read on a phone, so the phone decides the geometry: the page
    never scrolls sideways, the drawer rides the edge it opens from, and the
    notification sheet is a card under the bar rather than a popover that runs
    off the right of the screen."""

    def setUp(self):
        self.block = PANEL_CSS[PANEL_CSS.index("Phone width guard"):]

    def test_the_document_cannot_be_pulled_sideways(self):
        self.assertIn("overflow-x: clip", self.block)
        self.assertIn("max-inline-size: 100%", self.block)

    def test_the_drawer_rides_the_edge_it_opens_from(self):
        self.assertIn("inset-inline-start: 0", self.block)
        self.assertIn("inset-inline-end: auto", self.block)
        self.assertIn("inline-size: min(320px, 90vw)", self.block)
        self.assertIn("border-radius: 0", self.block)
        self.assertIn("body.is-panel.nav-open:not(.is-admin) .sidebar { transform: none; visibility: visible; }", self.block)

    def test_the_notification_sheet_is_inset_from_every_edge(self):
        self.assertIn("--pn-bar-h: 68px", self.block)
        self.assertIn("--pn-bar-h: 60px", self.block)
        self.assertIn("inset-inline: 0.7rem", self.block)
        self.assertIn("inset-block-start: calc(var(--pn-bar-h) + 0.7rem)", self.block)
        self.assertIn("max-block-size: calc(100dvh - var(--pn-bar-h) - 1.4rem)", self.block)
        self.assertIn("position: fixed", self.block)

    def test_the_sheet_scrolls_inside_itself(self):
        self.assertIn(".pn-notif__list { flex: 1 1 auto; min-block-size: 0; overscroll-behavior: contain; }", self.block)

    def test_the_sheet_slides_in_from_the_right(self):
        self.assertIn("animation: pn-notif-sheet 220ms var(--pn-ease) both", self.block)
        self.assertIn("from { opacity: 0; transform: translateX(18px); }", self.block)
        self.assertIn("body.is-panel:not(.is-admin) .pn-notif { animation: none; }", self.block)

    def test_the_sheet_text_is_larger_on_a_phone(self):
        self.assertIn(".pn-notif__copy strong { font-size: 1.06rem; line-height: 1.7; }", self.block)
        self.assertIn(".pn-notif__copy span { font-size: 1rem; line-height: 1.85; }", self.block)
        self.assertIn(".pn-notif__head strong { font-size: 1.2rem; }", self.block)


class AchievementsPhoneTest(unittest.TestCase):
    """The achievements page on a phone: one centered title, a single swipeable
    row of filters, a ready strip that reads as one sentence, and no card wide
    enough to drag the page sideways."""

    def setUp(self):
        self.filters = PANEL_CSS[PANEL_CSS.index(".gm-filters {"):]
        self.filters = self.filters[: self.filters.index("}")]
        self.grid = PANEL_CSS[PANEL_CSS.index(".gm-grid {"):]
        self.grid = self.grid[: self.grid.index("}")]

    def test_the_filters_are_one_scrollable_row(self):
        self.assertIn("flex-wrap: nowrap", self.filters)
        self.assertIn("overflow-x: auto", self.filters)
        self.assertIn("scroll-snap-type: x proximity", self.filters)
        self.assertIn("overscroll-behavior-inline: contain", self.filters)
        self.assertIn("flex: 0 0 auto", PANEL_CSS)
        self.assertIn("white-space: nowrap", PANEL_CSS)

    def test_the_cards_fit_the_column_rather_than_widening_it(self):
        self.assertIn("minmax(min(100%, 285px), 1fr)", self.grid)
        self.assertIn("min-width: 0", self.grid)

    def test_the_page_title_is_centered_on_a_phone(self):
        block = PANEL_CSS[PANEL_CSS.index("Achievements on a phone"):]
        self.assertIn("body.is-panel:not(.is-admin) .panel-heading--gm h1 { text-align: center; }", block)

    def test_the_ready_strip_stays_one_paragraph(self):
        self.assertIn(".gm-ready__copy {", PANEL_CSS)
        self.assertIn("overflow-wrap: anywhere", PANEL_CSS)
        ready = PANEL_CSS[PANEL_CSS.index(".gm-ready {"):]
        ready = ready[: ready.index("}")]
        self.assertIn("align-items: flex-start", ready)


if __name__ == "__main__":
    unittest.main()
