#!/usr/bin/env python3
"""
Static & structural verification suite for the MyBB AI PressAgent plugin.
Validates PHP delimiter balance, brace/parenthesis balance, MyBB plugin
lifecycle entrypoints, IN_MYBB security guards, and language/hook consistency.
"""

import os
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
UPLOAD = ROOT / "Upload"

EXPECTED_FILES = [
    "inc/plugins/ai_pressagent.php",
    "inc/plugins/ai_pressagent/llm_client.php",
    "inc/plugins/ai_pressagent/knowledge_base.php",
    "inc/plugins/ai_pressagent/moderator.php",
    "inc/plugins/ai_pressagent/forum_assistant.php",
    "inc/tasks/ai_pressagent.php",
    "admin/modules/tools/ai_pressagent.php",
    "inc/languages/english/ai_pressagent.lang.php",
    "inc/languages/english/admin/ai_pressagent.lang.php",
]


def strip_php_strings_and_comments(code: str) -> str:
    """Strip PHP comments and string literals to verify structural bracket balance."""
    out = []
    i = 0
    n = len(code)
    while i < n:
        # Line comment // or #
        if code[i:i + 2] == "//":
            while i < n and code[i] != "\n":
                i += 1
            continue
        if code[i] == "#":
            while i < n and code[i] != "\n":
                i += 1
            continue
        # Block comment /* ... */
        if code[i:i + 2] == "/*":
            i += 2
            while i < n - 1 and code[i:i + 2] != "*/":
                i += 1
            i += 2
            continue
        # Single-quoted string
        if code[i] == "'":
            i += 1
            while i < n:
                if code[i] == "\\":
                    i += 2
                    continue
                if code[i] == "'":
                    i += 1
                    break
                i += 1
            out.append("''")
            continue
        # Double-quoted string
        if code[i] == '"':
            i += 1
            while i < n:
                if code[i] == "\\":
                    i += 2
                    continue
                if code[i] == '"':
                    i += 1
                    break
                i += 1
            out.append('""')
            continue
        out.append(code[i])
        i += 1
    return "".join(out)


def check_bracket_balance(filepath: Path, content: str) -> list[str]:
    errors = []
    cleaned = strip_php_strings_and_comments(content)
    pairs = {"(": ")", "[": "]", "{": "}"}
    closing = {v: k for k, v in pairs.items()}
    stack = []
    for idx, ch in enumerate(cleaned):
        if ch in pairs:
            stack.append((ch, idx))
        elif ch in closing:
            if not stack or stack[-1][0] != closing[ch]:
                errors.append(f"{filepath}: Mismatched '{ch}' near offset {idx}")
                return errors
            stack.pop()
    if stack:
        ch, idx = stack[-1]
        errors.append(f"{filepath}: Unclosed '{ch}' opened near offset {idx}")
    return errors


def main() -> int:
    errors = []

    # 1. Check expected directory layout
    for rel in EXPECTED_FILES:
        p = UPLOAD / rel
        if not p.is_file():
            errors.append(f"Missing expected plugin file: Upload/{rel}")

    if errors:
        for e in errors:
            print(f"[FAIL] {e}")
        return 1

    # 2. Validate PHP files
    for rel in EXPECTED_FILES:
        p = UPLOAD / rel
        text = p.read_text(encoding="utf-8")
        if not text.startswith("<?php"):
            errors.append(f"Upload/{rel}: Does not start with '<?php'")
        if "lang.php" not in rel and "defined('IN_MYBB')" not in text:
            errors.append(f"Upload/{rel}: Missing IN_MYBB direct-access guard")
        errors.extend(check_bracket_balance(p, text))

    # 3. Validate MyBB plugin lifecycle functions & hook targets
    main_plugin = (UPLOAD / "inc/plugins/ai_pressagent.php").read_text(encoding="utf-8")
    required_Lifecycle = [
        "ai_pressagent_info",
        "ai_pressagent_install",
        "ai_pressagent_is_installed",
        "ai_pressagent_uninstall",
        "ai_pressagent_activate",
        "ai_pressagent_deactivate",
    ]
    for fn in required_Lifecycle:
        if f"function {fn}(" not in main_plugin:
            errors.append(f"Missing required MyBB lifecycle function: {fn}()")

    # Ensure every registered hook function is actually defined in ai_pressagent.php
    hook_Registrations = re.findall(r"add_hook\(\s*'[^']+'\s*,\s*'([^']+)'\s*\)", main_plugin)
    for hook_fn in hook_Registrations:
        if f"function {hook_fn}(" not in main_plugin:
            errors.append(f"Registered hook callback '{hook_fn}' is not defined in ai_pressagent.php")

    # 4. Validate multi-provider coverage in LLM client
    llm_code = (UPLOAD / "inc/plugins/ai_pressagent/llm_client.php").read_text(encoding="utf-8")
    for provider in ("openai", "anthropic", "gemini", "groq", "openrouter", "ollama"):
        if f"'{provider}'" not in llm_code:
            errors.append(f"LLM client missing provider support for: {provider}")

    # 5. Validate MyBB task entrypoint
    task_code = (UPLOAD / "inc/tasks/ai_pressagent.php").read_text(encoding="utf-8")
    if "function task_ai_pressagent(" not in task_code:
        errors.append("Task file missing function task_ai_pressagent($task)")

    if errors:
        for e in errors:
            print(f"[FAIL] {e}")
        return 1

    print(f"[PASS] Verified all {len(EXPECTED_FILES)} MyBB plugin files, {len(hook_Registrations)} hooks, 6 LLM providers, and bracket/syntax structure.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
