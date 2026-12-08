"""The result messages the site shows are floating cards, and they are shown in
full: nothing in the markup or the stylesheets shortens the text a person needs
to read. These are static checks over the sources; the rendered-markup probe
that exercises notice() lives with the server suites."""

import pathlib
import re
import unittest

ROOT = pathlib.Path(__file__).resolve().parent.parent
VIEWS = (ROOT / "src/views.php").read_text(encoding="utf-8")
MESSAGE_VIEWS = (ROOT / "src/message_views.php").read_text(encoding="utf-8")
ADMIN_VIEWS = (ROOT / "src/admin_views.php").read_text(encoding="utf-8")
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


if __name__ == "__main__":
    unittest.main()
