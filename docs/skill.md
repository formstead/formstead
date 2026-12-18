# Use the Formstead skill

The optional skill lets a coding agent prepare a form and connect it to your website without panel access. For a single task you can also paste a [setup prompt](https://formstead.dev/ai/) or share the [offline guide](https://formstead.dev/llms-full.txt).

## Install in a project

1. Open [the latest Formstead release](https://github.com/formstead/formstead/releases/latest). Download its **Source code (zip)** for the skill. The hosting ZIPs contain only the application and its installation files.
2. Inspect the extracted `skills/formstead` folder. Copy that whole folder into your agent’s project skills directory, outside the public site output. For Codex CLI, copy it to `.agents/skills/formstead/` in the project root. Inside that folder, keep `SKILL.md`, `examples/` and `references/` together. Replace the whole folder when upgrading.
3. Start a fresh session in the website project and check that your agent lists `formstead`. Try “Connect my contact form to Formstead.” If your agent cannot discover local skills, give it the path to SKILL.md and access to the folder. No Formstead CLI or MCP server is required.

## Choose a starting point

Tell the agent what you already have. Try “Walk me through installing Formstead on my DirectAdmin account”, “Connect to my existing inbox”, “Let me try Formstead locally” or “Move my current contact form without changing its design”. The [hosting guide](https://formstead.dev/docs/hosting.md) is also available offline as `references/hosting.md`. You operate the hosting panel and enter credentials privately.

## Review the handoff

For a new form, review the [definition](https://formstead.dev/docs/form-definition.md) locally and import it in your own panel. Check origins, labels and notification defaults before saving and enabling submissions. To keep an existing endpoint, edit the saved form instead of importing a copy.

Under **Integration**, review the configuration and choose **Copy AI instructions**. If the control is missing, update Formstead before continuing. Never share credentials or inbox contents. After changes, copy the saved configuration again. Have the agent test locally before authorizing one synthetic submission. Confirm one matching entry in Submissions.
