#!/usr/bin/env python3
"""Replay a realistic dirty/commit development session with incremental validation."""

from __future__ import annotations

import json
import os
import shutil
import subprocess
import threading
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
DEMO = Path(os.environ.get('KALY_DEMO_APP', str(ROOT.parent / 'kaly-demo-app')))
WORK = Path(os.environ.get('KALY_INCREMENTAL_WORKDIR', '/tmp/kaly-incremental-replay'))
OUT = Path(__file__).with_name('measurements.json')

BASE_ARGS = ['--bootstrap=tests/bootstrap.php', '--without=buggregator', '--json=.kaly-tests/report.json']
INC_ARGS = ['--incremental', *BASE_ARGS]
CHANGED_ARGS = ['--changed', *BASE_ARGS]


def run(cmd: list[str], cwd: Path, timeout: int | None = None) -> dict:
    report_path = cwd / '.kaly-tests/report.json'
    report_path.unlink(missing_ok=True)
    started = time.monotonic()
    proc = subprocess.run(cmd, cwd=cwd, text=True, capture_output=True, timeout=timeout)
    wall = time.monotonic() - started
    report = json.loads(report_path.read_text()) if report_path.exists() else {}
    tests = report.get('tests', []) if isinstance(report, dict) else []
    return {
        'cmd': ' '.join(cmd[2:]),
        'exit': proc.returncode,
        'wallMs': round(wall * 1000, 1),
        'runnerMs': round(float(report.get('totals', {}).get('timeMs', 0.0)), 1),
        'assertions': report.get('totals', {}).get('assertions'),
        'reused': sum(1 for case in tests if case.get('evidenceStatus') == 'validation-reuse'),
        'passed': report.get('totals', {}).get('passed'),
        'stdoutTail': '\n'.join(proc.stdout.splitlines()[-4:]),
        'stderrTail': '\n'.join(proc.stderr.splitlines()[-4:]),
    }


def shell(cmd: list[str], cwd: Path) -> None:
    subprocess.run(cmd, cwd=cwd, check=True, stdout=subprocess.DEVNULL)


def kaly(args: list[str], cwd: Path, timeout: int | None = None) -> dict:
    return run(['php', str(cwd / 'vendor/bin/kaly-tests'), *args], cwd, timeout)


def append(path: Path, text: str) -> None:
    with path.open('a') as handle:
        handle.write(text)


def state(cwd: Path) -> dict:
    path = cwd / '.kaly-tests/incremental.json'
    return json.loads(path.read_text()) if path.exists() else {'scopes': {}}


def prepare() -> Path:
    if WORK.exists():
        shutil.rmtree(WORK)
    ignore = shutil.ignore_patterns('.git', '.kaly-tests', 'var', 'temp', 'private')
    shutil.copytree(DEMO, WORK, ignore=ignore)
    shutil.rmtree(WORK / 'vendor/lekoala/kaly-tests/src', ignore_errors=True)
    shutil.copytree(ROOT / 'src', WORK / 'vendor/lekoala/kaly-tests/src')
    shell(['git', 'init', '-q'], WORK)
    shell(['git', 'add', '.'], WORK)
    shell(['git', '-c', 'user.name=Replay', '-c', 'user.email=replay@example.com', 'commit', '-qm', 'initial'], WORK)
    return WORK


def main() -> int:
    cwd = prepare()
    results: dict[str, object] = {'project': 'lekoala/kaly-demo-app', 'scenarios': {}}
    scenarios: dict[str, object] = results['scenarios']  # type: ignore[assignment]

    scenarios['fresh_reference'] = kaly(BASE_ARGS, cwd)
    scenarios['incremental_initial'] = kaly(INC_ARGS, cwd)
    initial_scopes = len(state(cwd).get('scopes', {}))

    docs = cwd / 'modules/Docs/src/Controller/DocsController.php'
    append(docs, '\n// validated documentation change\n')
    scenarios['incremental_uncommitted_module'] = kaly(INC_ARGS, cwd)
    scenarios['incremental_repeat_no_change'] = kaly(INC_ARGS, cwd)

    notifications = cwd / 'tests/Notifications/Channels.test.php'
    append(notifications, '\n// independent validation-scope change\n')
    scenarios['incremental_independent_scope_with_dirty_tree'] = kaly(INC_ARGS, cwd)
    shell(['git', 'add', '.'], WORK)
    shell(['git', '-c', 'user.name=Replay', '-c', 'user.email=replay@example.com', 'commit', '-qm', 'validated development changes'], WORK)
    scenarios['incremental_after_commit'] = kaly(INC_ARGS, cwd)

    append(docs, '\n// committed but not yet validated\n')
    shell(['git', 'add', '.'], WORK)
    shell(['git', '-c', 'user.name=Replay', '-c', 'user.email=replay@example.com', 'commit', '-qm', 'unvalidated committed change'], WORK)
    scenarios['incremental_unvalidated_commit'] = kaly(INC_ARGS, cwd)
    scenarios['changed_after_unvalidated_commit'] = kaly(CHANGED_ARGS, cwd)

    env_test = cwd / 'tests/Application/Env.test.php'
    original_env = env_test.read_text()
    env_test.write_text(original_env.replace('->toBeFalse();', '->toBeTrue();', 1))
    scenarios['incremental_failure'] = kaly(INC_ARGS, cwd)
    failure_scopes = sorted(state(cwd).get('scopes', {}))
    env_test.write_text(original_env)
    scenarios['incremental_failure_recovery'] = kaly(INC_ARGS, cwd)

    slow_test = cwd / 'tests/Notifications/Channels.test.php'
    original_slow = slow_test.read_text()
    slow_test.write_text(original_slow.replace('function () use ($factory): void {', 'function () use ($factory): void {\n        sleep(5);', 1))
    interrupted_cmd = ['timeout', '2', 'php', str(cwd / 'vendor/bin/kaly-tests'), *INC_ARGS]
    started = time.monotonic()
    proc = subprocess.run(interrupted_cmd, cwd=cwd, text=True, capture_output=True)
    scenarios['incremental_interrupted'] = {
        'exit': proc.returncode,
        'wallMs': round((time.monotonic() - started) * 1000, 1),
        'attemptedScopeReusable': 'tests/Notifications/Channels.test.php' in state(cwd).get('scopes', {}),
    }
    slow_test.write_text(original_slow)
    scenarios['incremental_interruption_recovery'] = kaly(INC_ARGS, cwd)

    # Concurrent source mutation during execution must prevent publication.
    mutation_target = cwd / 'modules/Docs/src/Controller/DocsController.php'
    concurrent_target = cwd / 'tests/Notifications/Channels.test.php'
    append(mutation_target, '\n// execute this scope freshly\n')
    before_mutation_test = concurrent_target.read_text()
    mutation_marker = cwd / '.kaly-tests/mutation-started'
    mutation_marker.unlink(missing_ok=True)
    concurrent_target.write_text(before_mutation_test.replace(
        'function () use ($factory): void {',
        'function () use ($factory): void {\n        file_put_contents(dirname(__DIR__, 2) . "/.kaly-tests/mutation-started", "started");\n        sleep(2);',
        1,
    ))
    mutation_observed = {'done': False}

    def mutate_during_run() -> None:
        deadline = time.monotonic() + 5.0
        while not mutation_marker.exists() and time.monotonic() < deadline:
            time.sleep(0.01)
        if not mutation_marker.exists():
            return
        append(concurrent_target, '\n// concurrent mutation\n')
        mutation_observed['done'] = True

    mutation_thread = threading.Thread(target=mutate_during_run)
    mutation_thread.start()
    try:
        scenarios['incremental_input_mutation'] = kaly(INC_ARGS, cwd)
    finally:
        mutation_thread.join(timeout=6.0)
        concurrent_target.write_text(before_mutation_test)
    if not mutation_observed['done']:
        raise RuntimeError('The concurrent mutation did not happen during the intended run')

    epoch_file = cwd / 'tests/incremental.php'
    epoch_file.write_text("""<?php

declare(strict_types=1);

return [
    'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    'epoch' => 'replay-epoch-1',
    'services' => [],
];
""")
    scenarios['incremental_epoch_one'] = kaly(INC_ARGS, cwd)
    epoch_file.write_text(epoch_file.read_text().replace('replay-epoch-1', 'replay-epoch-2'))
    scenarios['incremental_epoch_invalidated'] = kaly(INC_ARGS, cwd)

    # Ordinary --changed comparison over the same first three development steps.
    comparison = prepare()
    changed_results = {}
    append(comparison / 'modules/Docs/src/Controller/DocsController.php', '\n// validated documentation change\n')
    changed_results['module'] = kaly(CHANGED_ARGS, comparison)
    changed_results['repeat_no_change'] = kaly(CHANGED_ARGS, comparison)
    append(comparison / 'tests/Notifications/Channels.test.php', '\n// independent validation-scope change\n')
    changed_results['independent_scope_with_dirty_tree'] = kaly(CHANGED_ARGS, comparison)
    scenarios['changed_comparison'] = changed_results

    results['checks'] = {
        'initialScopes': initial_scopes,
        'failureInvalidatedEnvScope': 'tests/Application/Env.test.php' not in failure_scopes,
        'interruptedScopeReusable': scenarios['incremental_interrupted']['attemptedScopeReusable'],  # type: ignore[index]
        'unvalidatedCommitAssertions': scenarios['incremental_unvalidated_commit']['assertions'],  # type: ignore[index]
        'changedAfterUnvalidatedCommitCases': scenarios['changed_after_unvalidated_commit']['passed'],  # type: ignore[index]
    }
    totals = {
        'incrementalWorkflowWallMs': round(sum(float(scenarios[key]['wallMs']) for key in [  # type: ignore[index]
            'incremental_uncommitted_module', 'incremental_repeat_no_change', 'incremental_independent_scope_with_dirty_tree',
        ]), 1),
        'changedWorkflowWallMs': round(sum(float(changed_results[key]['wallMs']) for key in ['module', 'repeat_no_change', 'independent_scope_with_dirty_tree']), 1),
    }
    results['totals'] = totals
    OUT.write_text(json.dumps(results, indent=2) + '\n')
    print(json.dumps({'measurements': str(OUT), 'checks': results['checks'], 'totals': totals}, indent=2))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
