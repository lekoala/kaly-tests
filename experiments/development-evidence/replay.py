#!/usr/bin/env python3
"""Replay the minimal development-evidence lifecycle against a copied PHP app."""

import argparse
import json
import shutil
import subprocess
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
RUNNER = ROOT / "experiments/development-evidence/run.php"


def invoke(app: Path, output: Path, *args: str) -> dict:
    command = ["php", str(RUNNER), "--project=" + str(app), "--output=" + str(output), *args]
    started = time.perf_counter()
    proc = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    wall_ms = (time.perf_counter() - started) * 1000
    result = json.loads(output.read_text()) if output.exists() else {}
    result["wallMs"] = wall_ms
    result["invocationExitCode"] = proc.returncode
    result["stderr"] = proc.stderr[-2000:]
    return result


def summarize(name: str, result: dict) -> dict:
    timings = result.get("timings", {})
    return {
        "scenario": name,
        "exit": result.get("invocationExitCode"),
        "valid": result.get("validationSucceeded"),
        "affected": len(result.get("affectedFiles", [])),
        "reused": len(result.get("reusedFiles", [])),
        "executed": len(result.get("executedFiles", [])),
        "evidenceVerificationMs": timings.get("evidenceVerificationMs"),
        "executionMs": timings.get("executionMs"),
        "runnerTestMs": timings.get("runnerTestMs"),
        "acquisitionMs": timings.get("acquisitionMs"),
        "wallMs": result.get("wallMs"),
        "records": result.get("records"),
    }


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--project", required=True)
    parser.add_argument("--workspace", default=str(ROOT / ".temp/development-evidence-replay"))
    parser.add_argument("--output", default=str(ROOT / ".temp/development-evidence-replay-results.json"))
    args = parser.parse_args()

    source = Path(args.project).resolve()
    app = Path(args.workspace) / "app"
    shutil.rmtree(app.parent, ignore_errors=True)
    app.parent.mkdir(parents=True, exist_ok=True)
    shutil.copytree(source, app, symlinks=True)
    shutil.rmtree(app / ".git", ignore_errors=True)
    shutil.rmtree(app / ".kaly-tests", ignore_errors=True)

    (app / "tests/development-evidence.php").write_text("""<?php

declare(strict_types=1);

return [
    'php' => '8.4',
    'serviceContracts' => ['postgresql' => '18'],
    'policyVersion' => 1,
];
""")

    resolver = app / "modules/Pages/src/PageResolver.php"
    resolver_original = resolver.read_text()
    results = {}

    results["fresh-baseline"] = invoke(app, app.parent / "01-fresh.json")
    results["no-change-reuse"] = invoke(app, app.parent / "02-no-change.json")

    readme = app / "README.md"
    readme.write_text(readme.read_text() + "\n<!-- unrelated development-evidence replay -->\n")
    results["unrelated-change-reuse"] = invoke(app, app.parent / "03-unrelated.json")

    resolver.write_text(resolver.read_text() + "\n// relevant development-evidence replay input change\n")
    results["relevant-change-partial"] = invoke(app, app.parent / "04-relevant.json")

    results["forced-fresh"] = invoke(app, app.parent / "05-force.json", "--force")
    results["epoch-invalidation"] = invoke(app, app.parent / "06-epoch.json", "--epoch=development-epoch-2")

    broken = resolver.read_text().replace("if ($page === null) {", "if (true) {", 1)
    resolver.write_text(broken)
    results["subsequent-failure"] = invoke(app, app.parent / "07-failure.json", "--epoch=development-epoch-2")
    failure_store = json.loads((app / ".kaly-tests/development-evidence.json").read_text())
    failure_missing = sorted(set(results["subsequent-failure"].get("affectedFiles", [])) - set(failure_store.get("scopes", {}).keys()))

    resolver.write_text(resolver_original + "\n// relevant development-evidence replay input change\n")
    results["failure-requires-fresh"] = invoke(app, app.parent / "08-fixed.json", "--epoch=development-epoch-2")

    interrupted = invoke(app, app.parent / "09-interrupted.json", "--force", "--timeout=1", "--epoch=development-epoch-2")
    interrupted_store = json.loads((app / ".kaly-tests/development-evidence.json").read_text())
    results["interrupted-execution"] = interrupted

    results["final-recovery-fresh"] = invoke(app, app.parent / "10-recovery.json", "--epoch=development-epoch-2")

    summary = [summarize(name, result) for name, result in results.items()]
    payload = {
        "project": str(source),
        "copy": str(app),
        "summary": summary,
        "failureInvalidatedAffectedScopes": failure_missing,
        "interruptedExitCode": interrupted.get("executionExitCode"),
        "interruptedRemainingRecords": len(interrupted_store.get("scopes", {})),
        "scenarios": results,
    }
    output = Path(args.output)
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(json.dumps(payload, indent=2))
    print(json.dumps(summary, indent=2))
    print("failureInvalidatedAffectedScopes", len(failure_missing))
    print("interruptedExitCode", interrupted.get("executionExitCode"), "remaining", len(interrupted_store.get("scopes", {})))
    return 0


if __name__ == "__main__":
    sys.exit(main())
