# AGENTS.md — multi-sources-tiktok-downloader

## Working agreements

When you make changes in this package, follow these rules.

### 1. Test-Driven Development (TDD)

- Write a failing test first, then the minimum code to make it pass, then refactor.
- Never change behavior without a test that covers it. A bug fix starts with a test that reproduces the bug.
- Run the whole test suite before delivering and report the result.

### 2. Incremental delivery

- Deliver changes incrementally, in small, self-contained steps.
- Every delivery is a **zip file** that contains **all the added and edited files**, even if it is only one file. The zip keeps the package's relative paths so it can be extracted at the package root.
- Do not include unchanged files in the zip.

### 3. Removals

- If the change requires removing files or folders, say so **in the chat reply** with a list of `rm` commands (use `rm -r` for folders), relative to the package root. Example:

```console
rm src/OldClass.php
rm -r src/legacy
```

- Never put deleted files in the zip, and do not leave removals implicit.
