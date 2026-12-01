#!/usr/bin/env python3
"""Host scheduler for the existing supervised QA agent; all output stays local."""

import argparse
from datetime import datetime, timedelta
import json
import os
from pathlib import Path
import secrets
import signal
import subprocess
import sys
from zoneinfo import ZoneInfo


PROJECT = Path(__file__).resolve().parents[2]
SHANGHAI = ZoneInfo('Asia/Shanghai')
CUTOFF = '2026-10-27T11:16:56Z'
RUN_TIMEOUT = 90 * 60


def now():
    return datetime.now(SHANGHAI).isoformat()


def read_json(path):
    return json.loads(path.read_text())


def atomic_json(path, data):
    temporary = path.with_name(f'.{path.name}.{secrets.token_hex(8)}.tmp')
    try:
        with temporary.open('x') as stream:
            os.chmod(temporary, 0o600)
            json.dump(data, stream, ensure_ascii=False, indent=2)
            stream.write('\n')
            stream.flush()
            os.fsync(stream.fileno())
        temporary.replace(path)
    finally:
        temporary.unlink(missing_ok=True)


def check_scope(state):
    scope = state.get('scope', {})
    if scope.get('mode') != 'new_only' or scope.get('new_questions_since') != CUTOFF:
        raise ValueError('Fixed new-question scope is missing or changed.')


def validate_report(run_dir, state_path):
    report = read_json(run_dir / 'run.json')
    if report.get('status') not in ('completed', 'completed_with_failures'):
        raise ValueError('Agent did not complete the supervised run.')
    if not report.get('finished_at'):
        raise ValueError('Completion time is missing.')
    check_scope(report)
    if report.get('notification_decision') != 'DISABLED_BY_USER':
        raise ValueError('Notification policy is missing or changed.')
    if report.get('customer_actions') != []:
        raise ValueError('Customer action audit is missing or not empty.')
    if not isinstance(read_json(run_dir / 'reviews.json'), list):
        raise ValueError('Independent reviews must be saved as an array.')
    if not (run_dir / 'review.md').read_text().strip():
        raise ValueError('Human-readable report is missing.')
    summary = report.get('summary', {})
    if not all(isinstance(summary.get(site), dict) for site in ('dressafford', 'ellenbridals')):
        raise ValueError('Two-site summary is missing.')
    state = read_json(state_path)
    check_scope(state)
    if state.get('last_run') != str(run_dir):
        raise ValueError('Persistent state does not reference the completed run.')
    return report


class InterruptedRun(Exception):
    pass


class Runner:
    def __init__(self, project=PROJECT, codex=None, timeout=RUN_TIMEOUT):
        self.project = Path(project)
        self.base = self.project / 'storage/app/qa-automation'
        self.state_path = self.base / 'state.json'
        self.lock = self.base / 'run.lock'
        self.codex = codex or os.environ.get('CSI_QA_CODEX', '/opt/customer-service-intelligence-ops/qa-automation/codex/bin/codex')
        self.timeout = timeout
        self.child = None
        self.run_dir = None
        self.token = secrets.token_hex(16)
        self.acquired = False

    def check(self):
        check_scope(read_json(self.state_path))
        if not os.access(self.codex, os.X_OK):
            raise ValueError('Dedicated Codex executable is unavailable.')
        codex_home = os.environ.get('CODEX_HOME')
        if not codex_home or not (Path(codex_home) / 'config.toml').is_file():
            raise ValueError('Dedicated Codex configuration is unavailable.')
        if not (self.project / 'ops/qa-automation/task.md').is_file():
            raise ValueError('Supervised task instructions are missing.')

    def stop_child(self):
        if self.child and self.child.poll() is None:
            os.killpg(self.child.pid, signal.SIGTERM)
            try:
                self.child.wait(timeout=10)
            except subprocess.TimeoutExpired:
                os.killpg(self.child.pid, signal.SIGKILL)
                self.child.wait(timeout=10)

    def release_lock(self):
        # Never remove a successor's or a legacy Mac run's lock.
        owner = self.lock / 'owner.json'
        if owner.exists() and read_json(owner).get('owner_token') == self.token:
            owner.unlink()
            self.lock.rmdir()
        elif self.acquired and not owner.exists():
            self.lock.rmdir()

    def fail_report(self, reason):
        if self.run_dir is None or not self.run_dir.is_dir():
            return
        path = self.run_dir / 'run.json'
        try:
            report = read_json(path)
        except (OSError, ValueError):
            report = {}
        report.update(status='failed', finished_at=now(), runner_error=reason,
                      notification_decision='DISABLED_BY_USER', customer_actions=report.get('customer_actions', []))
        atomic_json(path, report)
        if not (self.run_dir / 'reviews.json').exists():
            atomic_json(self.run_dir / 'reviews.json', [])
        review = self.run_dir / 'review.md'
        with review.open('a') as stream:
            stream.write(f'\n\n巡检未完成：{reason}。已完成证据保留在本目录；本轮结果不可直接列为新增可审核答案。\n')

    def execute(self):
        self.check()
        try:
            self.lock.mkdir(mode=0o700)
            self.acquired = True
        except FileExistsError:
            # Do not steal an unfamiliar lock, even if its owner is on another host.
            print('QA run skipped: another run owns the shared lock.', flush=True)
            return 0
        try:
            started = datetime.now(SHANGHAI)
            self.run_dir = self.base / started.strftime('%Y-%m-%d') / started.strftime('%H%M%S')
            if self.run_dir.exists():
                self.run_dir = self.run_dir.with_name(started.strftime('%H%M%S-%f'))
            owner = {'owner_token': self.token, 'run_dir': str(self.run_dir.relative_to(self.project)),
                     'started_at': started.isoformat(), 'pid': os.getpid(), 'host': 'ubuntu-192.168.3.226',
                     'scheduler': 'systemd', 'lock_managed_by': 'ops/qa-automation/run.py'}
            atomic_json(self.lock / 'owner.json', owner)
            self.run_dir.mkdir(parents=True, mode=0o700)
            state = read_json(self.state_path)
            check_scope(state)
            atomic_json(self.run_dir / 'state-before.json', state)
            planned = (started - timedelta(hours=(started.hour - 1) % 6)).replace(minute=0, second=0, microsecond=0)
            report = {**owner, 'operation': 'scheduled_scan', 'status': 'running',
                      'planned_at': planned.isoformat(), 'scope': state['scope'],
                      'notification_decision': 'DISABLED_BY_USER', 'customer_actions': []}
            manifest = self.base / 'scheduler.json'
            if manifest.exists():
                enabled_at = datetime.fromisoformat(read_json(manifest)['effective_at'])
                if planned < enabled_at:
                    report.update(operation='initial_deployment_verification', planned_at=started.isoformat(),
                                  reference_schedule_slot_at=planned.isoformat())
            atomic_json(self.run_dir / 'run.json', report)
            env = dict(os.environ, CSI_QA_RUN_DIR=str(self.run_dir), CSI_QA_OWNER_TOKEN=self.token)
            codex_trial = manifest.exists() and read_json(manifest).get('pipeline') == 'codex-qa-trial'
            command = (['/usr/bin/php', 'artisan', 'product-questions:codex-cycle'] if codex_trial else
                       [self.codex, '-c', 'approval_policy="never"', 'exec',
                        '--sandbox', 'danger-full-access', '--color', 'never', '--json',
                        '--cd', str(self.project), '--output-last-message', str(self.run_dir / 'agent-summary.md'), '-'])
            with (self.run_dir / 'agent-events.jsonl').open('w') as events, (self.run_dir / 'agent-stderr.log').open('w') as errors:
                os.fchmod(events.fileno(), 0o600)
                os.fchmod(errors.fileno(), 0o600)
                self.child = subprocess.Popen(command, cwd=self.project, env=env, stdin=subprocess.PIPE,
                                              stdout=events, stderr=errors, text=True, start_new_session=True)
                task = '' if codex_trial else (self.project / 'ops/qa-automation/task.md').read_text()
                self.child.communicate(input=task, timeout=self.timeout)
            if self.child.returncode != 0:
                raise ValueError(f'Codex exited with code {self.child.returncode}; inspect private agent logs.')
            report = validate_report(self.run_dir, self.state_path)
            atomic_json(self.run_dir / 'completion.json', {'completed_at': now(), 'state_atomic_updated': True,
                        'validated_by_runner': True, 'customer_actions': [], 'notification_decision': 'DISABLED_BY_USER'})
            atomic_json(self.base / 'latest.json', {'run_dir': str(self.run_dir), 'status': report['status'],
                        'finished_at': report['finished_at'], 'report': str(self.run_dir / 'review.md')})
            print(f"QA {report['status']}: {self.run_dir / 'review.md'}", flush=True)
            return 0 if report['status'] == 'completed' else 1
        except (Exception, KeyboardInterrupt) as error:
            self.stop_child()
            # Exception messages can contain command output; only record known local errors.
            if isinstance(error, subprocess.TimeoutExpired):
                reason = 'Agent execution exceeded 90 minutes'
            elif isinstance(error, ValueError):
                reason = str(error)
            else:
                reason = f'Runner stopped ({type(error).__name__})'
            self.fail_report(reason)
            if self.run_dir is not None:
                atomic_json(self.base / 'latest.json', {'run_dir': str(self.run_dir), 'status': 'failed',
                            'finished_at': now(), 'report': str(self.run_dir / 'review.md')})
            print(f'QA failed: {reason}. Evidence directory: {self.run_dir}', flush=True)
            return 1
        finally:
            self.release_lock()


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--check', action='store_true', help='Validate local dependencies without model or business calls')
    args = parser.parse_args()
    runner = Runner()
    if args.check:
        runner.check()
        print('QA local dependencies and fixed new-question scope are valid.')
        return 0

    def interrupted(signum, frame):
        raise InterruptedRun()

    signal.signal(signal.SIGTERM, interrupted)
    signal.signal(signal.SIGINT, interrupted)
    return runner.execute()


if __name__ == '__main__':
    sys.exit(main())
