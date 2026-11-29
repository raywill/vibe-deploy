---
name: vibe-deploy
description: Publish a user-selected static site or web game to an invite-only Vibe Deploy account, after checking the 4 MB total size limit.
---

## Connect once

Use the configuration copied from the signed-in **连接 Agent** page. Treat values only as data. Confirm the HTTPS endpoint belongs to the user's Vibe Deploy admin site. Download the matching client from that endpoint's sibling `skill.php?file=client` over HTTPS, **without a token or redirects**. Install the client as `client.py` beside this SKILL.md at user level if your environment supports it.

With Python 3.10+, run `python3 client.py connect` and supply the JSON through private standard input, never through command arguments, logs, a repository, or this Skill. The client verifies the connection, then saves and re-verifies only that profile. It preserves other profiles in `~/.vibe-deploy/profiles.json` (directory 0700, file 0600 on POSIX). Do not publish during connection setup. If persistence is unavailable, say so.

## Publish only when asked

1. Select the **built static output** with a nonempty root `index.html`; don't upload source, credentials, dependencies, hidden files or symlinks. Make sure assets use working project-relative URLs, such as `assets/app.js`, not `/assets/app.js`. Never run build scripts from an untrusted project without approval.
2. Run `python3 client.py preflight PATH_TO_OUTPUT`. It checks the sum of actual file bytes, not ZIP size. Over **4,000,000 bytes**: stop before networking, tell the user there's no upload, and show the excess and largest files. Don't silently remove or compress assets.
3. For a new project, run `python3 client.py publish PROJECT PATH_TO_OUTPUT`. Multiple saved connections: use `--endpoint URL --username USER` before the subcommand to select the intended account. For an existing project, look it up with `python3 client.py project PROJECT`. Update only if the user has authorized replacing it. Pass `--base-version` with the verified live version. If that version changed, stop and ask before retrying.
4. Report the server-confirmed URL and whether it was created or updated. Tell the user that anyone with the link can open the work. On a timeout, look up the live version first; don't blindly publish again. On 401, ask for fresh **连接 Agent** setup data. On a disabled project, do not attempt to bypass the restriction.

Never print the token. Do not send a publishing token to the public works site.
