"""The result messages the site shows are floating cards, and they are shown in
full: nothing in the markup or the stylesheets shortens the text a person needs
to read. They are also alerts rather than copy: a result of an action never
lands as a coloured block inside the page. These are static checks over the
sources; the rendered-markup probe that exercises notice() lives with the
server suites."""

import pathlib
import re
import unittest

ROOT = pathlib.Path(__file__).resolve().parent.parent
VIEWS = (ROOT / "src/views.php").read_text(encoding="utf-8")
MESSAGE_VIEWS = (ROOT / "src/message_views.php").read_text(encoding="utf-8")
ADMIN_VIEWS = (ROOT / "src/admin_views.php").read_text(encoding="utf-8")
DARYCHEH_VIEWS = (ROOT / "src/darycheh_views.php").read_text(encoding="utf-8")
DARYCHEH_JS = (ROOT / "public/assets/darycheh.js").read_text(encoding="utf-8")
SUPPORT_JS = (ROOT / "public/assets/support.js").read_text(encoding="utf-8")
ADMIN_UI = (ROOT / "src/admin_ui.php").read_text(encoding="utf-8")
ADMIN_USERS = (ROOT / "src/admin_users_pages.php").read_text(encoding="utf-8")
ADMIN_SUPPORT = (ROOT / "src/admin_support_pages.php").read_text(encoding="utf-8")
ADMIN_JS = (ROOT / "public/assets/admin.js").read_text(encoding="utf-8")
ADMIN_PANEL_CSS = (ROOT / "public/assets/admin-panel.css").read_text(encoding="utf-8")
PANEL_CSS = (ROOT / "public/assets/panel.css").read_text(encoding="utf-8")
SITE_CSS = (ROOT / "public/assets/style.css").read_text(encoding="utf-8")


def rules(css, needle):
    """Every declaration block whose selector mentions the needle."""
    found = []
    for selector, body in re.findall(r"([^{}]+)\{([^{}]*)\}", css):
        if needle in selector:
            found.append(body)
    return "\n".join(found)


class FlashMessagesAreComplete(unittest.TestCase):
    def test_the_panel_toast_keeps_the_whole_message(self):
        block = rules(PANEL_CSS, ".pn-toast-body p")
        self.assertTrue(block, "the toast message has its own rule")
        self.assertNotIn("text-overflow", block, "the toast text is not cut with an ellipsis")
        self.assertNotIn("nowrap", block, "a long toast message may wrap instead of overflowing")

    def test_the_site_flash_keeps_the_whole_message(self):
        block = rules(SITE_CSS, ".site-flash")
        self.assertTrue(block, "the site flash has its own rules")
        self.assertNotIn("text-overflow", block, "the site flash text is not cut with an ellipsis")
        self.assertNotIn("nowrap", block, "a long site message may wrap instead of overflowing")

    def test_the_cards_stay_small_and_centred(self):
        panel = rules(PANEL_CSS, ".pn-toast-region").replace(" ", "")
        self.assertIn("position:fixed", panel, "the panel toast floats over the page")
        self.assertIn("align-items:center", panel, "the panel toast is centred in its column")
        site = rules(SITE_CSS, ".site-flash").replace(" ", "")
        self.assertIn("position:fixed", site, "the site flash floats over the page")
        self.assertIn("justify-content:center", site, "the site flash is centred")
        self.assertIn("max-width", rules(PANEL_CSS, ".pn-toast-item"))
        self.assertIn("max-width", rules(SITE_CSS, ".site-flash .notice"))

    def test_a_message_is_rendered_as_text_not_as_a_summary(self):
        # Both renderers write the stored text straight into the card.
        self.assertIn("h($text)", VIEWS)
        self.assertIn("flash_card($texts[$code]", MESSAGE_VIEWS)

    def test_the_page_body_does_not_repeat_the_sign_out_sentence(self):
        self.assertNotIn("admin_notice_box", ADMIN_VIEWS)

    def test_the_stage_explains_an_invalid_answer_as_an_alert(self):
        self.assertNotIn("dr-form-error", DARYCHEH_VIEWS)
        self.assertNotIn("dr-form-error", DARYCHEH_JS)
        self.assertIn('window.pnToast(message, "error")', DARYCHEH_JS)

    def test_the_admin_panel_queues_results_for_its_toast_stack(self):
        for page in (ADMIN_USERS, ADMIN_SUPPORT):
            self.assertNotIn("adm-alert--ok", page, "no result is printed into the page")
            self.assertIn("adm_notice(", page, "the result goes to the toast stack")
        self.assertIn("data-adm-toast-auto", ADMIN_UI)
        self.assertIn("data-adm-toast-auto", ADMIN_JS, "the script dismisses it after a few seconds")
        self.assertIn("adm-toast--'.$tone", ADMIN_UI, "the item carries its tone as a class")
        self.assertIn(".adm-toast--warn", ADMIN_PANEL_CSS)

    def test_support_results_are_alerts_while_field_errors_stay_put(self):
        self.assertIn("const notify = (node, text, kind)", SUPPORT_JS)
        self.assertIn("window.pnToast(text", SUPPORT_JS)
        self.assertIn("say(sendError, 'پیام خالی را نمی‌توان فرستاد.', 'error')", SUPPORT_JS)


if __name__ == "__main__":
    unittest.main()
