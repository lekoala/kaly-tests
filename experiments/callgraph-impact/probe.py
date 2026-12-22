#!/usr/bin/env python3
"""Compare callgraph 1.8.0 and 1.9.1 as external fact producers for test-impact selection.

The script creates a small Git fixture, applies one focused change per scenario,
runs both callgraph versions against identical workspaces and writes a structured
summary to measurements.json. It intentionally does not integrate callgraph into
the runner: the experiment measures which static facts are available and which
selection decisions must remain owned by kaly-tests.
"""

from __future__ import annotations

import json
import os
import shutil
import subprocess
import sys
import time
from pathlib import Path
from typing import Any


def absolute_path(value: str) -> Path:
    return Path(os.path.expandvars(value)).expanduser().resolve()


HERE = Path(__file__).resolve().parent
REPO = HERE.parents[1]
WORK = absolute_path(os.environ.get('KALY_CALLGRAPH_WORKDIR', '/tmp/kaly-callgraph-impact'))
OUT = HERE / 'measurements.json'

BINARIES = {
    '1.8.0': os.environ.get(
        'CALLGRAPH_180',
        str(Path.home() / '.cache/callgraph-versions/v1.8.0/callgraph/bin/linux-x86_64/callgraph'),
    ),
    '1.9.1': os.environ.get(
        'CALLGRAPH_191',
        str(Path.home() / '.cache/callgraph-versions/v1.9.1/callgraph/bin/linux-x86_64/callgraph'),
    ),
}

SCENARIOS = [
    'service_method',
    'repository_method',
    'constructor_contract',
    'dynamic_dispatch',
    'syntax_error',
    'deep_chain',
]

FIXTURE: dict[str, str] = {
    'src/Booking/ClockInterface.php': '''<?php

declare(strict_types=1);

namespace Probe\\Booking;

interface ClockInterface
{
    public function now(): string;
}
''',
    'src/Booking/FixedClock.php': '''<?php

declare(strict_types=1);

namespace Probe\\Booking;

final class FixedClock implements ClockInterface
{
    public function now(): string
    {
        return '2026-01-01T12:00:00Z';
    }
}
''',
    'src/Booking/AppointmentRepository.php': '''<?php

declare(strict_types=1);

namespace Probe\\Booking;

final class AppointmentRepository
{
    /** @return array{id: int, cancelled: bool} */
    public function find(int $id): ?array
    {
        return ['id' => $id, 'cancelled' => false];
    }

    public function markCancelled(int $id): void
    {
    }
}
''',
    'src/Booking/AppointmentService.php': '''<?php

declare(strict_types=1);

namespace Probe\\Booking;

final class AppointmentService
{
    public function __construct(
        private readonly AppointmentRepository $repository,
        private readonly ClockInterface $clock,
    ) {
    }

    public function cancel(int $id): bool
    {
        $appointment = $this->repository->find($id);
        if ($appointment === null) {
            return false;
        }
        $this->repository->markCancelled($id);
        return $this->clock->now() !== '';
    }
}
''',
    'src/Booking/BookingResources.php': '''<?php

declare(strict_types=1);

namespace Probe\\Booking;

final class BookingResources
{
    public static function appointmentService(
        AppointmentRepository $repository,
        ClockInterface $clock,
    ): AppointmentService {
        return new AppointmentService($repository, $clock);
    }
}
''',
    'src/Booking/DynamicCancellation.php': '''<?php

declare(strict_types=1);

namespace Probe\\Booking;

final class DynamicCancellation
{
    public function cancel(AppointmentService $service, string $method): bool
    {
        return $service->{$method}(42);
    }
}
''',
    'resources.php': '''<?php

declare(strict_types=1);

use Probe\\Booking\\AppointmentRepository;
use Probe\\Booking\\AppointmentService;
use Probe\\Booking\\BookingResources;
use Probe\\Booking\\ClockInterface;
use Probe\\Booking\\FixedClock;

final class ResourceDefinitionsProbe
{
    /** @param class-string $type */
    public function factory(string $type, callable $factory): void
    {
    }
}

$resources = new ResourceDefinitionsProbe();
$resources->factory(ClockInterface::class, static fn (): ClockInterface => new FixedClock());
$resources->factory(AppointmentRepository::class, static fn (): AppointmentRepository => new AppointmentRepository());
$resources->factory(
    AppointmentService::class,
    static fn (
        AppointmentRepository $repository,
        ClockInterface $clock,
    ): AppointmentService => new AppointmentService($repository, $clock),
);
$resources->factory('named-' . AppointmentService::class, BookingResources::appointmentService(...));
''',
    'tests/functions.php': '''<?php

declare(strict_types=1);

namespace Kaly\\Tests;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final class Test
{
    public function __construct(public readonly ?string $name = null)
    {
    }
}

#[Attribute(Attribute::TARGET_METHOD)]
final class Dataset
{
    public function __construct(public readonly string|array $cases)
    {
    }
}

function test(string $name, callable $test): void
{
}

function expect(mixed $actual): object
{
    return new class($actual) {
        public function __construct(private readonly mixed $actual)
        {
        }

        public function toBe(mixed $expected): void
        {
        }
    };
}
''',
    'tests/booking.test.php': '''<?php

declare(strict_types=1);

namespace Probe\\Tests;

use Probe\\Booking\\AppointmentService;

use function Kaly\\Tests\\expect;
use function Kaly\\Tests\\test;

test('functional cancellation', function (AppointmentService $service): void {
    expect($service->cancel(42))->toBe(true);
});
''',
    'tests/AppointmentTest.php': '''<?php

declare(strict_types=1);

namespace Probe\\Tests;

use Kaly\\Tests\\Dataset;
use Kaly\\Tests\\Test;
use Probe\\Booking\\AppointmentService;

use function Kaly\\Tests\\expect;

final class AppointmentTest
{
    #[Test]
    #[Dataset(cases: 'existing appointment')]
    public function cancellation(AppointmentService $service): void
    {
        expect($service->cancel(42))->toBe(true);
    }
}
''',
    'tests/BookingContract.php': '''<?php

declare(strict_types=1);

namespace Probe\\Tests;

use Kaly\\Tests\\Dataset;
use Kaly\\Tests\\Test;
use Probe\\Booking\\AppointmentService;

use function Kaly\\Tests\\expect;

abstract class BookingContract
{
    #[Test]
    #[Dataset(cases: 'inherited appointment')]
    public function cancellationContract(AppointmentService $service): void
    {
        expect($service->cancel(42))->toBe(true);
    }
}
''',
    'tests/InheritedAppointmentTest.php': '''<?php

declare(strict_types=1);

namespace Probe\\Tests;

final class InheritedAppointmentTest extends BookingContract
{
}
''',
    'tests/dynamic.test.php': '''<?php

declare(strict_types=1);

namespace Probe\\Tests;

use Probe\\Booking\\AppointmentService;
use Probe\\Booking\\DynamicCancellation;

use function Kaly\\Tests\\expect;
use function Kaly\\Tests\\test;

test('dynamic cancellation', function (DynamicCancellation $cancellation, AppointmentService $service): void {
    expect($cancellation->cancel($service, 'cancel'))->toBe(true);
});
''',
    'tests/deep.test.php': '''<?php

declare(strict_types=1);

namespace Probe\\Tests;

use Probe\\Deep\\Level10;

use function Kaly\\Tests\\expect;
use function Kaly\\Tests\\test;

test('deep chain', function (Level10 $service): void {
    expect($service->run())->toBe(true);
});
''',
}


def deep_level(index: int) -> str:
    if index == 0:
        return '''<?php

declare(strict_types=1);

namespace Probe\\Deep;

final class Level0
{
    public function run(): bool
    {
        return true;
    }
}
'''

    previous = f'Level{index - 1}'
    return f'''<?php

declare(strict_types=1);

namespace Probe\\Deep;

final class Level{index}
{{
    public function __construct(private readonly {previous} $next)
    {{
    }}

    public function run(): bool
    {{
        return $this->next->run();
    }}
}}
'''


def fixture_files() -> dict[str, str]:
    files = dict(FIXTURE)
    for index in range(11):
        files[f'src/Deep/Level{index}.php'] = deep_level(index)
    return files


def write_fixture(root: Path) -> None:
    for relative, contents in fixture_files().items():
        path = root / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(contents)


def run_cmd(cmd: list[str], cwd: Path) -> subprocess.CompletedProcess[str]:
    return subprocess.run(cmd, cwd=cwd, text=True, capture_output=True, check=False)


def git(root: Path, args: list[str]) -> None:
    result = run_cmd(['git', *args], root)
    if result.returncode != 0:
        raise RuntimeError(f"git {' '.join(args)} failed: {result.stderr}")


def mutate(root: Path, scenario: str) -> None:
    def replace(relative: str, old: str, new: str) -> None:
        path = root / relative
        contents = path.read_text()
        if old not in contents:
            raise RuntimeError(f'mutation target not found in {relative}: {old}')
        path.write_text(contents.replace(old, new, 1))

    if scenario in {'service_method', 'dynamic_dispatch', 'syntax_error'}:
        replace(
            'src/Booking/AppointmentService.php',
            "return $this->clock->now() !== '';",
            "return $this->clock->now() !== '' && $id > 0;",
        )
    elif scenario == 'repository_method':
        replace(
            'src/Booking/AppointmentRepository.php',
            "return ['id' => $id, 'cancelled' => false];",
            "return ['id' => $id, 'cancelled' => false, 'probe' => true];",
        )
    elif scenario == 'constructor_contract':
        replace(
            'src/Booking/AppointmentService.php',
            'private readonly ClockInterface $clock,',
            'private readonly ClockInterface $clock,\n        private readonly bool $strict = false,',
        )
    elif scenario == 'deep_chain':
        replace('src/Deep/Level0.php', 'return true;', 'return true; // changed')

    if scenario == 'syntax_error':
        (root / 'tests/broken.test.php').write_text('''<?php

declare(strict_types=1);

test('broken', function (): void {
    if (true) {
''')


def prepare(scenario: str) -> Path:
    root = WORK / scenario
    shutil.rmtree(root, ignore_errors=True)
    root.mkdir(parents=True)
    write_fixture(root)
    git(root, ['init', '-q', '-b', 'main'])
    git(root, ['add', '-A'])
    git(root, ['-c', 'user.name=Probe', '-c', 'user.email=probe@example.test', 'commit', '-qm', 'fixture'])
    mutate(root, scenario)
    return root


def create_workspace_marker(marker: Path) -> None:
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, 'O_NOFOLLOW', 0)
    try:
        descriptor = os.open(marker, flags, 0o600)
    except FileExistsError as error:
        raise RuntimeError(f'probe workspace marker appeared concurrently: {marker}') from error

    with os.fdopen(descriptor, 'w') as handle:
        handle.write('owned by experiments/callgraph-impact/probe.py\n')


def prepare_workspace() -> None:
    marker = WORK / '.kaly-callgraph-impact-workspace'
    if WORK.exists():
        if WORK.is_symlink() or not WORK.is_dir():
            raise RuntimeError(f'probe workspace is not a real directory: {WORK}')
        if marker.is_symlink():
            raise RuntimeError(f'probe workspace marker cannot be a symlink: {marker}')
        if marker.exists() and not marker.is_file():
            raise RuntimeError(f'probe workspace marker is not a regular file: {marker}')
        if not marker.exists() and any(WORK.iterdir()):
            raise RuntimeError(
                f'probe workspace {WORK} is not empty or probe-owned; '
                'remove it yourself or choose KALY_CALLGRAPH_WORKDIR',
            )
    else:
        WORK.mkdir(parents=True)

    if not marker.exists():
        create_workspace_marker(marker)


def prepare_real_repository() -> Path:
    """Clone the current committed kaly-tests revision and make one small Runtime change."""
    root = WORK / 'kaly-tests-real'
    shutil.rmtree(root, ignore_errors=True)
    result = run_cmd(['git', 'clone', '-q', str(REPO), str(root)], WORK)
    if result.returncode != 0:
        raise RuntimeError(f'cannot clone kaly-tests for the scale smoke: {result.stderr}')

    runtime = root / 'src/Runtime.php'
    contents = runtime.read_text()
    needle = "        $definition = new TestDefinition('runtime', $callback);"
    if needle not in contents:
        raise RuntimeError('the Runtime::invoke smoke mutation target no longer exists')
    runtime.write_text(contents.replace(needle, '        // probe mutation\n' + needle, 1))
    return root


def callgraph(binary: str, args: list[str], root: Path, clear_cache: bool = True) -> tuple[dict[str, Any] | list[Any], float, str]:
    if clear_cache:
        shutil.rmtree(root / '.callgraph', ignore_errors=True)
    started = time.monotonic()
    env = dict(os.environ)
    env['CALLGRAPH_STATS'] = '0'
    result = subprocess.run(
        [binary, *args, '--project', str(root), '--format', 'json'],
        cwd=root,
        text=True,
        capture_output=True,
        check=False,
        env=env,
    )
    elapsed = round((time.monotonic() - started) * 1000, 1)
    if result.returncode != 0:
        raise RuntimeError(f"callgraph {' '.join(args)} failed for {binary}: {result.stderr}")
    try:
        document, _end = json.JSONDecoder().raw_decode(result.stdout)
        return document, elapsed, result.stderr
    except json.JSONDecodeError as error:
        raise RuntimeError(f'invalid JSON from callgraph {binary}: {result.stdout[:300]}') from error


def compact_endpoint(row: dict[str, Any]) -> dict[str, Any]:
    return {
        key: row.get(key)
        for key in ('level', 'file', 'container', 'caller', 'line', 'uncertain', 'via', 'fqn', 'id', 'label')
        if key in row
    } | ({'attributes': row['attributes']} if 'attributes' in row else {})


def compact_impact(document: dict[str, Any], elapsed_ms: float) -> dict[str, Any]:
    symbols = []
    for file_row in document.get('files', []):
        for symbol in file_row.get('symbols', []):
            symbols.append({
                'file': file_row.get('file'),
                'kind': symbol.get('kind'),
                'container': symbol.get('container'),
                'name': symbol.get('name'),
                'fqn': symbol.get('fqn'),
                'id': symbol.get('id'),
                'changed': symbol.get('changed'),
                'traversal': symbol.get('traversal'),
                'uncertainEdges': symbol.get('uncertainEdges'),
                'callers': [compact_endpoint(caller) for caller in symbol.get('callers', [])],
                'tests': [compact_endpoint(test) for test in symbol.get('tests', [])],
            })

    test_files = sorted({
        test['file']
        for symbol in symbols
        for test in symbol['tests']
        if test.get('file') is not None
    })

    return {
        'elapsedMs': elapsed_ms,
        'summary': document.get('summary'),
        'traversal': document.get('traversal'),
        'unanalyzed': document.get('unanalyzed'),
        'unmapped': document.get('unmapped'),
        'testFiles': test_files,
        'symbols': symbols,
    }


def first_json_row(document: list[Any] | dict[str, Any]) -> dict[str, Any]:
    if isinstance(document, list):
        return document[0]
    return document


def remove_workspace_prefix(value: Any, root: Path) -> Any:
    prefix = str(root) + '/'
    if isinstance(value, str):
        return value.replace(prefix, '')
    if isinstance(value, list):
        return [remove_workspace_prefix(item, root) for item in value]
    if isinstance(value, dict):
        return {key: remove_workspace_prefix(item, root) for key, item in value.items()}
    return value


def compact_outlines(outlines: dict[str, tuple[dict[str, Any] | list[Any], float]], root: Path) -> dict[str, Any]:
    result: dict[str, Any] = {}

    booking = first_json_row(outlines['tests/booking.test.php'][0])
    booking_calls = booking.get('calls', [])
    result['functionalTest'] = {
        'imports': booking.get('imports', {}),
        'closures': booking.get('closures', []),
        'cancelCalls': [
            {key: call.get(key) for key in ('caller', 'target', 'resolved', 'type', 'category') if key in call}
            for call in booking_calls
            if call.get('target') == 'cancel'
        ],
    }

    resources = first_json_row(outlines['resources.php'][0])
    resource_calls = resources.get('calls', [])
    result['resources'] = {
        'imports': resources.get('imports', {}),
        'closures': resources.get('closures', []),
        'factoryReferences': [
            {key: call.get(key) for key in ('caller', 'type', 'target', 'resolved', 'category', 'handler') if key in call}
            for call in resource_calls
            if call.get('target') == 'BookingResources::appointmentService'
        ],
        'serviceInstantiations': [
            {key: call.get(key) for key in ('caller', 'type', 'target', 'resolved', 'category') if key in call}
            for call in resource_calls
            if call.get('target') == 'AppointmentService' and call.get('type') == 'new'
        ],
    }

    appointment = first_json_row(outlines['tests/AppointmentTest.php'][0])
    result['attributedClassTest'] = {
        'containers': appointment.get('containers', []),
        'methods': [
            {key: method.get(key) for key in ('container', 'name', 'params', 'returnType', 'attributes') if key in method}
            for method in appointment.get('methods', [])
        ],
    }

    contract = first_json_row(outlines['tests/BookingContract.php'][0])
    child = first_json_row(outlines['tests/InheritedAppointmentTest.php'][0])
    result['inheritance'] = {
        'contractContainers': contract.get('containers', []),
        'contractMethods': [
            {key: method.get(key) for key in ('container', 'name', 'params', 'attributes') if key in method}
            for method in contract.get('methods', [])
        ],
        'childContainers': child.get('containers', []),
    }

    dynamic = first_json_row(outlines['src/Booking/DynamicCancellation.php'][0])
    result['dynamicDispatch'] = {
        'methods': dynamic.get('methods', []),
        'dynamicCalls': [
            {key: call.get(key) for key in ('caller', 'type', 'target', 'resolved', 'category') if key in call}
            for call in dynamic.get('calls', [])
            if call.get('category') == 'dynamic_call'
        ],
    }

    return remove_workspace_prefix(result, root)


def derive_capabilities(version_results: dict[str, Any]) -> dict[str, Any]:
    service = version_results['scenarios']['service_method']['impact']
    repository = version_results['scenarios']['repository_method']['impact']
    constructor = version_results['scenarios']['constructor_contract']['impact']
    dynamic = version_results['scenarios']['dynamic_dispatch']['impact']
    syntax = version_results['scenarios']['syntax_error']['impact']
    deep = version_results['scenarios']['deep_chain']['impact']
    outlines = version_results['outlines']

    functional_closures = outlines['functionalTest']['closures']
    resource_closures = outlines['resources']['closures']
    service_tests = [
        test
        for symbol in service['symbols']
        for test in symbol['tests']
    ]
    constructor_symbols = constructor['symbols']
    constructor_callers = [
        caller
        for symbol in constructor_symbols
        for caller in symbol['callers']
    ]

    inherited_declaration = any(
        test.get('container', '').endswith('BookingContract') or test.get('container') == 'BookingContract'
        for test in service_tests
    )
    inherited_concrete = any('InheritedAppointmentTest' in (test.get('container') or '') for test in service_tests)

    return {
        'functionalClosureIdentity': any(test.get('label') or test.get('caller', '').startswith('{closure@') for test in service_tests),
        'functionalClosureTypedDependencies': any(
            any('AppointmentService' in parameter for parameter in closure.get('params', []))
            for closure in functional_closures
        ),
        'anonymousFactoryNodes': any(
            closure.get('label') == 'factory(AppointmentService::class)' for closure in resource_closures
        ),
        'anonymousFactoryTypedDependencies': any(
            closure.get('label') == 'factory(AppointmentService::class)'
            and any('AppointmentRepository' in parameter for parameter in closure.get('params', []))
            and any('ClockInterface' in parameter for parameter in closure.get('params', []))
            for closure in resource_closures
        ),
        'firstClassCallableReference': bool(outlines['resources']['factoryReferences']),
        'constructorFactoryCallers': sorted({caller.get('caller') for caller in constructor_callers if caller.get('caller')}),
        'constructorTestsSelected': sorted({test.get('file') for symbol in constructor_symbols for test in symbol['tests']}),
        'attributeArguments': bool(
            outlines['attributedClassTest']['methods']
            and outlines['attributedClassTest']['methods'][0].get('attributes')
        ),
        'canonicalFqn': any(symbol.get('fqn') and symbol.get('id') for symbol in service['symbols']),
        'inheritedDeclarationReported': inherited_declaration,
        'inheritedConcreteClassReported': inherited_concrete,
        'indirectClassTestsInRepositoryScenario': sorted({
            test.get('file') for symbol in repository['symbols'] for test in symbol['tests'] if test.get('container')
        }),
        'dynamicCallsVisibleInOutline': len(outlines['dynamicDispatch']['dynamicCalls']),
        'dynamicImpactUncertainty': dynamic.get('traversal', {}).get('uncertainEdges') if dynamic.get('traversal') else None,
        'realRepositoryContractHarnessesReportedAsTests': [
            file for file in version_results.get('realRepositorySmoke', {}).get('testFiles', [])
            if file.startswith('tests/contracts/')
        ],
        'realRepositorySmokeElapsedMs': version_results.get('realRepositorySmoke', {}).get('elapsedMs'),
        'realRepositorySmokeWarmElapsedMs': version_results.get('realRepositorySmoke', {}).get('warmElapsedMs'),
        'syntaxUnanalyzed': syntax.get('unanalyzed'),
        'syntaxUnmapped': syntax.get('unmapped'),
        'deepTraversal': deep.get('traversal'),
        'deepTestsSelected': deep.get('testFiles'),
    }


def main() -> int:
    binaries = {version: absolute_path(binary) for version, binary in BINARIES.items()}
    missing = [version for version, binary in binaries.items() if not binary.is_file()]
    if missing:
        for version in missing:
            print(f'missing callgraph {version}: {binaries[version]}', file=sys.stderr)
        print('set CALLGRAPH_180 and CALLGRAPH_191 to the two binaries', file=sys.stderr)
        return 2

    measurements: dict[str, Any] = {
        'harness': 'experiments/callgraph-impact/probe.py',
        'fixtureFiles': len(fixture_files()),
        'scenarios': SCENARIOS,
        'versions': {},
    }

    prepare_workspace()
    real_root = prepare_real_repository()

    for version, binary_path in binaries.items():
        binary = str(binary_path)
        version_result: dict[str, Any] = {'scenarios': {}}
        outline_workspace: Path | None = None

        real_document, real_elapsed, _real_stderr = callgraph(binary, ['impact'], real_root)
        warm_document, warm_elapsed, _warm_stderr = callgraph(binary, ['impact'], real_root, clear_cache=False)
        if warm_document != real_document:
            raise RuntimeError(f'warm and cold impact documents differ for callgraph {version}')
        real_smoke = compact_impact(real_document, real_elapsed)
        real_smoke['warmElapsedMs'] = warm_elapsed
        version_result['realRepositorySmoke'] = real_smoke

        for scenario in SCENARIOS:
            root = prepare(scenario)
            document, elapsed, _stderr = callgraph(binary, ['impact'], root)
            version_result['scenarios'][scenario] = {
                'impact': compact_impact(document, elapsed),
            }
            if scenario == 'service_method':
                outline_workspace = root

        assert outline_workspace is not None
        outline_paths = [
            'tests/booking.test.php',
            'resources.php',
            'tests/AppointmentTest.php',
            'tests/BookingContract.php',
            'tests/InheritedAppointmentTest.php',
            'src/Booking/DynamicCancellation.php',
        ]
        raw_outlines = {}
        for path in outline_paths:
            raw_outlines[path] = callgraph(binary, [path], outline_workspace)
        version_result['outlines'] = compact_outlines(raw_outlines, outline_workspace)
        version_result['capabilities'] = derive_capabilities(version_result)
        measurements['versions'][version] = version_result

    OUT.write_text(json.dumps(measurements, indent=2) + '\n')
    print(f'wrote {OUT}')
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
