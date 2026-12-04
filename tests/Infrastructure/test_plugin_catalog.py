"""The real trial's verified plugin pins must remain discoverable by the resolver."""
import json
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[2] / 'BaseLine/Consolidador/Consolidador-v8.3.3'


class TrialPluginCatalog(unittest.TestCase):
    def test_every_staging_validated_plugin_is_pinned_in_the_default_catalog(self):
        evidence = json.loads((ROOT / 'config/plugin-validation-2026-11-23.json').read_text(encoding='utf-8-sig'))
        catalog = json.loads((ROOT / 'config/plugin-compatibility-catalog.json').read_text(encoding='utf-8-sig'))['entries']
        self.assertEqual(evidence['status'], 'STAGING_UPGRADE_AND_SMOKE_PASSED')
        self.assertEqual(len(evidence['plugins']), 17)
        observed = '''auth_uniquelogin block_completion_progress customcertelement_daterange
format_etask format_multitopic format_onetopic format_tiles local_automatic_badges local_mailtest
mod_attendance mod_chat mod_choicegroup mod_customcert mod_evoting mod_hvp mod_questionnaire
mod_scheduler mod_survey mod_vpl qbehaviour_adaptive_adapted_for_coderunner qbehaviour_selfassess
qtype_blocklymoodle qtype_coderunner qtype_recordrtc quiz_answersheets quiz_archive quiz_archiver
quiz_export theme_academi theme_adaptable theme_almondb theme_degrade theme_moove'''.split()
        self.assertEqual(len(observed), 33)
        self.assertFalse(set(observed) - set(catalog))
        for plugin in evidence['plugins']:
            with self.subTest(plugin=plugin['component']):
                entry = catalog[plugin['component']]
                for field in ['repository', 'commit', 'tree_sha256', 'version', 'requires']:
                    self.assertEqual(entry[field], plugin[field], field)
        self.assertIn('block_completion_progress', catalog)
        self.assertNotIn('block_progress', catalog, 'The obsolete block is archived, not installed as active code')


if __name__ == '__main__':
    unittest.main()
