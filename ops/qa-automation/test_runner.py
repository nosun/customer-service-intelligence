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


class RunnerTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.base = self.root / 'storage/app/qa-automation'
        self.base.mkdir(parents=True)
        self.state = {'scope': {'mode': 'new_only', 'new_questions_since': module.CUTOFF},
                      'questions': {'dressafford:900': {'verdict': 'needs_business_evidence'}},
                      'milestones': {'day14': 'preserved'}}
        module.atomic_json(self.base / 'state.json', self.state)
        self.task = self.root / 'ops/qa-automation/task.md'
        self.task.parent.mkdir(parents=True)
        self.task.write_text('synthetic task only')
        self.codex_home = self.root / 'codex-home'
        self.codex_home.mkdir()
        (self.codex_home / 'config.toml').write_text('')
        self.env = patch.dict(os.environ, {'CODEX_HOME': str(self.codex_home)})
        self.env.start()
        self.addCleanup(self.env.stop)

    def fake_agent(self, script):
        path = self.root / 'fake-codex'
        path.write_text('#!/usr/bin/python3\nimport os,json\nfrom pathlib import Path\n'
                        'p=Path(os.environ["CSI_QA_RUN_DIR"])\n'
                        'base=p.parents[1]\n' + script)
        path.chmod(0o700)
        return path

    def successful_agent(self, prefix=''):
        return self.fake_agent(prefix + '\n'
            'r=json.loads((p/"run.json").read_text())\n'
            'r.update(status="completed",finished_at="synthetic",summary={"dressafford":{},"ellenbridals":{}})\n'
            '(p/"run.json").write_text(json.dumps(r))\n'
            '(p/"reviews.json").write_text("[]")\n'
            '(p/"review.md").write_text("Synthetic completed report")\n'
            's=json.loads((base/"state.json").read_text())\n'
            's["last_run"]=str(p)\n'
            '(base/"state.json").write_text(json.dumps(s))\n')

    def test_completed_run_preserves_state_and_releases_legacy_compatible_lock(self):
        agent = self.successful_agent('assert json.loads((base/"run.lock/owner.json").read_text())["owner_token"]==os.environ["CSI_QA_OWNER_TOKEN"]')
        runner = module.Runner(self.root, str(agent))
        self.assertEqual(runner.execute(), 0)
        self.assertFalse((self.base / 'run.lock').exists())
        self.assertTrue(module.read_json(runner.run_dir / 'completion.json')['validated_by_runner'])
        state = module.read_json(self.base / 'state.json')
        self.assertEqual(state['questions'], self.state['questions'])
        self.assertEqual(state['milestones'], self.state['milestones'])
        self.assertEqual((runner.run_dir / 'agent-events.jsonl').stat().st_mode & 0o777, 0o600)

    def test_legacy_mac_lock_is_never_stolen(self):
        lock = self.base / 'run.lock'
        lock.mkdir()
        module.atomic_json(lock / 'owner.json', {'owner_token': 'mac-owner', 'started_at': '2026-10-01'})
        original = (lock / 'owner.json').read_bytes()
        runner = module.Runner(self.root, str(self.fake_agent('raise Exception("must not run")')))
        self.assertEqual(runner.execute(), 0)
        self.assertEqual((lock / 'owner.json').read_bytes(), original)
        self.assertIsNone(runner.run_dir)

    def test_changed_scope_does_not_launch_or_take_lock(self):
        state = {**self.state, 'scope': {'mode': 'historical'}}
        module.atomic_json(self.base / 'state.json', state)
        runner = module.Runner(self.root, str(self.fake_agent('raise Exception("must not run")')))
        with self.assertRaises(ValueError):
            runner.execute()
        self.assertFalse((self.base / 'run.lock').exists())

    def test_zero_exit_without_report_is_failure_and_preserves_partial_evidence(self):
        agent = self.fake_agent('(p/"partial.json").write_text("{\\"request_id\\":123}")\n')
        runner = module.Runner(self.root, str(agent))
        self.assertEqual(runner.execute(), 1)
        self.assertEqual(module.read_json(runner.run_dir / 'run.json')['status'], 'failed')
        self.assertEqual(module.read_json(runner.run_dir / 'partial.json')['request_id'], 123)
        self.assertFalse((self.base / 'run.lock').exists())
        self.assertEqual(module.read_json(self.base / 'latest.json')['status'], 'failed')

    def test_nonzero_agent_exit_is_failure_even_if_it_writes_a_completed_report(self):
        agent = self.successful_agent()
        agent.write_text(agent.read_text() + '\nraise SystemExit(7)\n')
        runner = module.Runner(self.root, str(agent))
        self.assertEqual(runner.execute(), 1)
        self.assertIn('code 7', module.read_json(runner.run_dir / 'run.json')['runner_error'])

    def test_timeout_stops_agent_and_releases_lock(self):
        agent = self.fake_agent('import time\n(p/"partial.json").write_text("{}")\ntime.sleep(20)\n')
        runner = module.Runner(self.root, str(agent), timeout=0.2)
        self.assertEqual(runner.execute(), 1)
        self.assertIsNotNone(runner.child.poll())
        self.assertFalse((self.base / 'run.lock').exists())
        self.assertTrue((runner.run_dir / 'partial.json').exists())

    def test_missing_site_summary_is_rejected(self):
        agent = self.successful_agent()
        agent.write_text(agent.read_text() + '\nr["summary"].pop("ellenbridals")\n(p/"run.json").write_text(json.dumps(r))\n')
        runner = module.Runner(self.root, str(agent))
        self.assertEqual(runner.execute(), 1)

    def test_notification_policy_change_is_rejected(self):
        agent = self.successful_agent()
        agent.write_text(agent.read_text() + '\nr["notification_decision"]="NOTIFY"\n(p/"run.json").write_text(json.dumps(r))\n')
        runner = module.Runner(self.root, str(agent))
        self.assertEqual(runner.execute(), 1)

    def test_first_manual_verification_does_not_claim_a_slot_before_activation(self):
        module.atomic_json(self.base / 'scheduler.json', {'effective_at': '2099-01-01T00:00:00+08:00'})
        runner = module.Runner(self.root, str(self.successful_agent()))
        self.assertEqual(runner.execute(), 0)
        report = module.read_json(runner.run_dir / 'run.json')
        self.assertEqual(report['operation'], 'initial_deployment_verification')
        self.assertEqual(report['planned_at'], report['started_at'])
        self.assertIn('reference_schedule_slot_at', report)


if __name__ == '__main__':
    os.umask(0o077)
    unittest.main()
