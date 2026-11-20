# Installation for Claude Code

## Recommended repository layout

Copy the seven specialist skill folders and the Master Skill into:

```text
your-noventix-repository/
├── .claude/
│   └── skills/
│       ├── noventix-design-engineering/
│       │   └── SKILL.md
│       ├── visual-browser-qa/
│       │   └── SKILL.md
│       ├── pixel-perfect-redesign/
│       │   └── SKILL.md
│       ├── interactive-ui-engineering/
│       │   └── SKILL.md
│       ├── motion-design/
│       │   └── SKILL.md
│       ├── information-architecture/
│       │   └── SKILL.md
│       ├── ux-writing/
│       │   └── SKILL.md
│       └── design-quality-audit/
│           └── SKILL.md
└── docs/
    └── design-system/
        ├── BRAND-FOUNDATIONS.md
        ├── DESIGN-TOKENS.md
        └── ...
```

The folder name is the skill invocation name. Keep each skill's `SKILL.md` at the root of its folder.

## Copy commands

Run from the extracted package directory. Adjust the destination if your repository is elsewhere.

```bash
mkdir -p /path/to/noventix/.claude/skills
mkdir -p /path/to/noventix/docs/design-system

cp -R MASTER-SKILL /path/to/noventix/.claude/skills/noventix-design-engineering
cp -R SKILLS/* /path/to/noventix/.claude/skills/
cp DESIGN-SYSTEM/*.md /path/to/noventix/docs/design-system/
```

If the Master Skill folder is copied as `MASTER-SKILL`, rename it to `noventix-design-engineering` as shown above.

## Invocation

In Claude Code, from the NOVENTIX repository root:

```text
/noventix-design-engineering
Redesign the [exact page/route]. Implement the changes in the existing project, preserve all current behavior, and use the relevant specialist skills. Inspect the browser tooling available in this environment before claiming visual QA.
```

Direct specialist calls:

```text
/visual-browser-qa
/pixel-perfect-redesign
/interactive-ui-engineering
/motion-design
/information-architecture
/ux-writing
/design-quality-audit
```

Use direct calls when you explicitly want one specialist task. Use the Master Skill for normal design-engineering work.

## Verify Claude discovered the skills

1. Start Claude Code in the repository root.
2. Ask it to list the NOVENTIX skills it can invoke.
3. Confirm all eight skill names are discovered.
4. Invoke `/noventix-design-engineering` for a small inspection task and verify it reads `docs/design-system/`.
5. If slash commands are not discovered, check that folder names and `SKILL.md` paths match the structure above, then restart the Claude Code session.

Claude Code behavior and supported frontmatter can evolve. If the installed Claude Code version uses a different project-skill convention, follow its current local documentation and preserve the skill names/content.
