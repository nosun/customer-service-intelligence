import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('qa_runner', Path(__file__).with_name('run.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class TrialSchedulerTest(unittest.TestCase):
    def test_rejects_scope_expansion_and_customer_actions(self):
        with self.assertRaises(ValueError):
            module.check_scope({'scope': {'mode': 'all', 'new_questions_since': module.CUTOFF}})
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            scope = {'mode': 'new_only', 'new_questions_since': module.CUTOFF}
            state = root / 'state.json'
            module.atomic_json(state, {'scope': scope, 'last_run': str(root)})
            report = {'scope': scope, 'status': 'completed', 'finished_at': '2026-11-23T10:00:00+08:00',
                      'summary': {'dressafford': {}, 'ellenbridals': {}}, 'notification_decision': 'DISABLED_BY_USER', 'customer_actions': []}
            module.atomic_json(root / 'run.json', report)
            module.atomic_json(root / 'reviews.json', [])
            (root / 'review.md').write_text('No new questions; both sites checked.')
            self.assertEqual('completed', module.validate_report(root, state)['status'])
            report['customer_actions'] = [{'type': 'send'}]
            module.atomic_json(root / 'run.json', report)
            with self.assertRaises(ValueError):
                module.validate_report(root, state)

    def test_pipeline_uses_php_cycle_and_preserves_scope_without_outer_codex_or_n8n(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            base = root / 'storage/app/qa-automation'
            base.mkdir(parents=True)
            (root / 'ops/qa-automation').mkdir(parents=True)
            (root / 'ops/qa-automation/task.md').write_text('trial')
            home = root / 'agent-home'
            home.mkdir()
            (home / 'config.toml').write_text('model="fixture"')
            codex = root / 'codex-fixture'
            codex.write_text('#!/bin/sh\nexit 99\n')
            codex.chmod(0o700)
            scope = {'mode': 'new_only', 'new_questions_since': module.CUTOFF}
            module.atomic_json(base / 'state.json', {'scope': scope, 'preserved': 'history'})
            module.atomic_json(base / 'scheduler.json', {'pipeline': 'codex-qa-trial', 'effective_at': '2026-01-01T00:00:00+08:00'})
            (root / 'artisan').write_text('''<?php
if (($argv[1] ?? '') !== 'product-questions:codex-cycle') exit(4);
$d=getenv('CSI_QA_RUN_DIR');
$s=json_decode(file_get_contents('storage/app/qa-automation/state.json'),true);
$r=json_decode(file_get_contents($d.'/run.json'),true);
$r['status']='completed';$r['finished_at']='2026-11-23T10:00:00+08:00';
$r['summary']=['dressafford'=>['checked'=>true],'ellenbridals'=>['checked'=>true]];
file_put_contents($d.'/run.json',json_encode($r));
file_put_contents($d.'/reviews.json','[]');file_put_contents($d.'/review.md','Trial report');
$s['last_run']=$d;file_put_contents('storage/app/qa-automation/state.json',json_encode($s));
''')
            with patch.dict(os.environ, {'CODEX_HOME': str(home)}):
                result = module.Runner(project=root, codex=str(codex), timeout=20).execute()
            self.assertEqual(0, result)
            self.assertEqual('history', json.loads((base / 'state.json').read_text())['preserved'])
            self.assertFalse((base / 'run.lock').exists())
            latest = json.loads((base / 'latest.json').read_text())
            self.assertEqual('completed', latest['status'])


if __name__ == '__main__':
    unittest.main()
