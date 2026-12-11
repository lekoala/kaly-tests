# Kaly Tests skill for consuming projects

Use this template to give a coding agent a testing workflow for a PHP project
that uses `lekoala/kaly-tests`. It works alongside the project's existing test
runners and framework conventions.

## Adapt the skill

1. Copy the skill folder into your agent's project skills directory. The
   [installation commands](../../README.md#agent-skill-for-applications) use
   the default Composer and Codex paths.
2. Record the project's actual task interface and test commands, composition
   and selection paths, disposable environment requirements, and CI checks in
   its repository instructions and configuration. Do not assume Composer scripts
   are the task interface. Include catalog conventions and evidence policy where
   the project uses them.
3. If useful, add a pointer like this to the project's `AGENTS.md`:

   ```markdown
   Use the `kaly-tests` skill for test design, resource composition, temporary
   probes, and local test selection. Follow this project's documented task
   interface and required integration checks.
   ```

Composer installs package files. The agent discovers the copied skill through
its own configuration. When upgrading the template, review it against the
installed version's [public API](../../docs/public-api.md) and the project's
testing practices. Use optional features only when the installed version
supports them and the project has adopted them.
