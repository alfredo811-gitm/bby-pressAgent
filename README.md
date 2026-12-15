<div align="center">

# ✦ MyBB AI PressAgent ✦
### `Full-Suite Native AI Forum Management Plugin for MyBB 1.8.x`

[![Status](https://img.shields.io/badge/STATUS-ONLINE-00f5d4?style=for-the-badge&labelColor=080b18)](#features)
[![MyBB](https://img.shields.io/badge/MYBB-1.8.x-2563eb?style=for-the-badge&labelColor=080b18)](#installation)
[![Version](https://img.shields.io/badge/VERSION-1.0.0-b517ff?style=for-the-badge&labelColor=080b18)](#)
[![License](https://img.shields.io/badge/LICENSE-MIT-ff4d8d?style=for-the-badge&labelColor=080b18)](LICENSE)

```text
┌──────────────────────────────────────────────────────────────┐
│  INCOMING TRANSMISSION // MYBB AI PRESSAGENT                 │
│                                                              │
│  Mission: Autonomous support replies, spam & toxicity        │
│  moderation, RAG knowledge retrieval, thread summaries,      │
│  scheduled topic seeding, and Admin CP analytics.            │
│                                                              │
│  SIGNAL STRENGTH: ██████████ 100%                             │
└──────────────────────────────────────────────────────────────┘
```

</div>

---

## Overview

**MyBB AI PressAgent** is a drop-in native PHP plugin for **MyBB 1.8.x** that equips your forum with a configurable multi-provider AI agent. Everything runs directly inside MyBB using native hooks, `PostDataHandler`, MyBB's background `Task Manager`, and an integrated **Admin CP Control Center**—no external Node/Python server required.

---

## Features

| Module | Capabilities |
| :--- | :--- |
| **Multi-Provider LLM Engine** | Native support for **OpenAI** (`gpt-4o-mini`, `gpt-4.1`), **Anthropic Claude** (`claude-3-5-haiku-latest`, `claude-sonnet-4-0`), **Google Gemini** (`gemini-2.0-flash`), **Groq**, **OpenRouter**, and **Local Ollama** / custom OpenAI-compatible endpoints. |
| **Auto-Reply & Support Bot** | Automatically answers new threads, responds when `@mentioned` (`@PressAgent`, `@AI`, or custom `@support`), respects per-forum allowlists and per-thread reply caps, and formats responses cleanly in MyBB MyCode (`[b]`, `[code]`, `[list]`). |
| **Knowledge Base (RAG)** | Store forum rules, FAQs, billing policies, and troubleshooting guides in the Admin CP. Relevant entries are automatically retrieved and injected into the system prompt before answering user posts. |
| **AI Content Moderation** | Scans incoming threads and replies using fast local link/keyword heuristics + LLM risk scoring (`0–100`). Supports **Smart Mode** (hold moderate risk in MyBB's Moderation Queue, block `88+` severe spam/phishing), **Queue**, **Block**, or **Shadow Log-Only**. |
| **AJAX Thread Summarizer** | Injects an interactive **AI Thread Summary** bar at the top of `showthread.php` (`TL;DR`, key takeaways, and resolution status) powered by `xmlhttp.php` with automatic database caching invalidated only when new replies arrive. |
| **Topic Seeder & Scheduler** | Generate engaging discussion starter threads on demand from the Admin CP or automatically on a recurring schedule via MyBB's `inc/tasks/ai_pressagent.php` background worker. |
| **Admin CP Control Center** | Located at **Admin CP → Tools & Maintenance → AI PressAgent** with 6 tabs: *Overview & Analytics*, *Moderation Review*, *Knowledge Base (RAG)*, *Topic Seeder*, *Provider Playground*, and *Task Queue & Audit Logs*. |

---

## Repository Structure

```text
Upload/                                           # Copy contents directly into your MyBB root directory
├── admin/
│   └── modules/
│       └── tools/
│           └── ai_pressagent.php                 # Admin CP 6-tab management dashboard
└── inc/
    ├── languages/
    │   └── english/
    │       ├── ai_pressagent.lang.php            # Frontend language strings
    │       └── admin/
    │           └── ai_pressagent.lang.php        # Admin CP language strings
    ├── plugins/
    │   ├── ai_pressagent.php                     # Core MyBB plugin hooks, installer, templates & settings
    │   └── ai_pressagent/
    │       ├── llm_client.php                    # Multi-provider HTTP client (OpenAI/Claude/Gemini/Groq/OpenRouter/Ollama)
    │       ├── knowledge_base.php                # Lexical + priority RAG document retriever
    │       ├── moderator.php                     # Heuristic + LLM spam/toxicity classifier
    │       └── forum_assistant.php               # Auto-reply, MyCode normalizer, thread summarizer & topic seeder
    └── tasks/
        └── ai_pressagent.php                     # MyBB Task Manager worker (every 5 minutes)
tools/
├── verify_plugin.py                              # Structural & hook verification script
└── package_plugin.sh                             # Builds distributable ZIP archive
```

---

## Installation

1. **Upload Files**
   Copy everything inside the `Upload/` folder directly into the root directory of your MyBB 1.8.x installation (so `Upload/inc/plugins/ai_pressagent.php` lands at `<your-mybb-root>/inc/plugins/ai_pressagent.php`).

2. **Install & Activate**
   Log in to your **MyBB Admin CP** → **Configuration** → **Plugins** → locate **MyBB AI PressAgent** and click **Install & Activate**.
   * During installation, the plugin automatically creates its 5 database tables, registers a dedicated `PressAgent` bot user account, seeds a starter Knowledge Base guideline entry, injects the summary widget into `showthread`, and registers the 5-minute background task.

3. **Configure Your AI Provider**
   Navigate to **Admin CP → Configuration → Settings → MyBB AI PressAgent Settings**:
   * Select your **AI LLM Provider** (`OpenAI`, `Anthropic`, `Google Gemini`, `Groq`, `OpenRouter`, or `Ollama`).
   * Paste your **Provider API Key** and desired **Model Name** (or leave blank to use the provider's recommended default).
   * Select which forums enable **Auto-Reply** and choose your preferred **Moderation Enforcement Action**.

4. **Test in the Admin CP Playground**
   Open **Admin CP → Tools & Maintenance → AI PressAgent → Provider Playground** to verify connectivity, latency, RAG document matching, and moderation scoring before going live.

---

## Development & Verification

Run the verification script to validate file layout, `IN_MYBB` security guards, MyBB plugin lifecycle functions, hook callbacks, and PHP structural syntax:

```bash
python3 tools/verify_plugin.py
```

Build a ready-to-upload MyBB plugin `.zip` bundle:

```bash
bash tools/package_plugin.sh
```

---

## License

Released under the [MIT License](LICENSE).
