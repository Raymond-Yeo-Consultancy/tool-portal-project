# Migration plan: moving Primary Science Lab on to the Synology NAS

## Context
Primary Science Lab (23 tools, the Revision Quiz, the Parent Report) is finished and lives in the GitHub repository `Raymond-Yeo-Consultancy/tool-portal-project` (version v45). At the moment each device keeps its own quiz records. The goal is to run the site from the family's Synology DS420+ so that:

- the whole site sits behind a family passcode, with a second parent passcode for the Parent Report and answer sheet;
- Kenn's and Max's answers are saved in one place on the NAS and show in the Parent Report from any device;
- it is reachable at home and over Tailscale first, and on the public internet only later, when Raymond chooses.

The login and saving code is already written, tested here and pushed (`server/` folder). Nothing has been done on the NAS yet. This plan is the written route for the move. It follows the NAS brief: one step at a time, exact commands or DSM clicks, the expected result stated, nothing existing touched, no passwords in chat.

**Marked Unknown** below means it has not been seen on this NAS; a check in Stage 0 or Stage 4 settles it before anything depends on it.

## What ends up where

```
/volume2/web/sciencelab/
├── public/index.php        the document root: the ONLY web-served folder
├── lib/gate.php, api.php   login and records code
├── set-passcodes.php       run by hand to set the two passcodes
├── site/                   the website: index.html, css/, js/, tools/, quiz/
├── data/                   made by the app: kenn.jsonl, max.jsonl, best.json, cleared.json
└── private/                made by the app: passcodes.php (scrambled), sessions/, backups/, attempts.json
```

From the repository: `server/public` → `public`, `server/lib` → `lib`, `server/set-passcodes.php` → top of the app folder, and `index.html`, `css`, `js`, `tools`, `quiz` → `site`. The site is opened at `http://<NAS>:<port>/index.php/index.html`.

## Stage 0: read-only checks (Raymond, on the NAS)
```
uname -m; free -m; df -h /volume1 /volume2
ls /volume2/web /volume2/apps
sudo netstat -tlnp | grep LISTEN
ls /var/packages | grep -i -E "webstation|apache|php|nginx"
ls /usr/local/bin | grep -i php
```
What these decide:
- **Free space and memory:** the site is under 5 MB; this is only a sanity check.
- **Ports in use:** two free ports are chosen from the result, one for testing at home (HTTP) and one for HTTPS. Ports 80, 443, 444, 899, 5000, 5001, 6080 and 50909 are never used.
- **`sciencelab` not already present** in `/volume2/web`.
- **PHP command name** (Unknown; expected something like `php84`), needed in Stage 3.

## Stage 1: copy the files to the NAS (Raymond, from the Windows laptop)
1. On GitHub, open the repository, then Code > Download ZIP, and unzip it on the laptop.
2. On the mapped drive `Y:` (the `web` share) create `sciencelab` with sub-folders `public`, `lib`, `site`.
3. Copy as in "What ends up where" above.
4. Because writes over mapped drives sometimes do not stick, confirm on the NAS:
   ```
   cd /volume2/web/sciencelab
   ls public lib; ls site
   find site/css -type f | wc -l; find site/js -type f | wc -l; find site/tools -type f | wc -l; find site/quiz -type f | wc -l
   ```
   Expected: `public` has `index.php`; `lib` has `api.php gate.php`; `site` has `css index.html js quiz tools`; the four counts are **1, 56, 23, 3**. `set-passcodes.php` is in the app folder.

## Stage 2: folders the app writes to, and permissions (Raymond, on the NAS)
PHP runs as the DSM user `http`. It must read `public`, `lib`, `site` and read/write `data` and `private`.
```
cd /volume2/web/sciencelab
sudo mkdir -p data private
sudo chown -R http:http data private
sudo chmod 770 data private
sudo -u http test -r lib/gate.php && sudo -u http test -r site/index.html && echo "can read"
sudo -u http test -w data && sudo -u http test -w private && echo "can write"
```
Expected: `can read` and `can write`. If either is missing, Synology's own folder permissions (ACLs) are in the way; fixed with File Station > Properties > Permission for user `http`, before going on.

## Stage 3: set the two passcodes (Raymond, on the NAS; never in chat)
```
cd /volume2/web/sciencelab
sudo -u http <php command from Stage 0> set-passcodes.php
```
It asks for the family passcode twice and the parent passcode twice (nothing shows while typing), each at least 12 characters and different from each other. Expected last line: `Saved.` Store both in Bitwarden. Check: `sudo ls -l private/passcodes.php` shows owner `http`.

## Stage 4: create the website in Web Station (Raymond, in DSM)
1. **Script Language Settings:** create a new PHP 8.4 profile named `php84-sciencelab` (a new profile, so `php84-networth` is not touched). Display errors off. No extra extensions needed.
2. **Web Service:** create a Native Script Language Website using that profile, back end Nginx, document root `web/sciencelab/public`.
3. **Web Portal:** create a port-based portal for that service on the free HTTP port chosen in Stage 0 (HTTPS is added in Stage 8).

Then check from the laptop at home, replacing `<port>` (Tailscale address shown; the home address works the same):
```
curl -s -o NUL -w "%{http_code} %{redirect_url}\n" http://100.90.66.0:<port>/
curl -s -o NUL -w "%{http_code}\n" http://100.90.66.0:<port>/index.php/index.html
curl -s -o NUL -w "%{http_code}\n" http://100.90.66.0:<port>/index.php/js/players.js
curl -s -o NUL -w "%{http_code}\n" http://100.90.66.0:<port>/lib/gate.php
curl -s -o NUL -w "%{http_code}\n" http://100.90.66.0:<port>/private/passcodes.php
curl -s -o NUL -w "%{http_code}\n" http://100.90.66.0:<port>/data/kenn.jsonl
curl -s -o NUL -w "%{http_code}\n" http://100.90.66.0:<port>/site/js/players.js
```
Expected: `302 .../index.php/index.html`, then `401`, `401`, and `404` for the last four (those folders are outside the document root, so the web server cannot hand them out).

**Decision point (Unknown): does Nginx pass addresses like `/index.php/quiz/index.html` to PHP?** If the second line gives 404 or "File not found" instead of 401, it does not. Then stop; the fallback is one of: switch this site's back end to Apache (if the package is installed), or a small change in `gate.php` to take the page from a `?p=` parameter. I prepare and test whichever is needed before continuing.

## Stage 5: first sign-in and checks at home
1. In a browser open `http://100.90.66.0:<port>/`. Expected: the passcode page only.
2. Type one wrong passcode, then check what address the NAS records for the laptop:
   ```
   sudo cat /volume2/web/sciencelab/private/attempts.json
   ```
   Expected: an entry with the laptop's own address. If it shows the NAS's or a proxy's address instead, every visitor looks the same to the lock-out, and I adjust the code before the site goes public.
3. Type the family passcode. Expected: the home page, with **v45** in the footer.
4. Play a quiz as Kenn, then:
   ```
   sudo wc -l /volume2/web/sciencelab/data/kenn.jsonl
   ```
   Expected: 10 lines (one per answer). The quiz page says "Your answers are saved on the family server."
5. Open the Parent Report. Expected: it asks for the parent passcode, then shows Kenn's 10 answers.
6. On a second device: sign in, choose Kenn. Expected: the same best score and mistakes.

## Stage 6: the boys' devices
- On each device, at home: open the address, type the family passcode once (it lasts 30 days), add to the home screen.
- Any answers already saved on a device from the GitHub version are **not** carried over automatically, because browser storage is tied to the site address. If they matter, download the spreadsheet file from the old Parent Report first; otherwise the record starts fresh on the NAS.
- Away from home the device needs Tailscale switched on until Stage 8 is done. With no connection, answers wait on the device and are sent when it next reaches the NAS.

## Stage 7: backup (Raymond)
The records are `/volume2/web/sciencelab/data` and the clear-backups are in `private/backups`. Which shared folders Hyper Backup covers is Unknown; check that the `web` share is included, or add it. Nothing else on the NAS needs backing up for this app (the site files are in GitHub).

## Stage 8: going public (only when Raymond says so)
1. Web Station: add an HTTPS portal for the site on the second free port.
2. DSM > Control Panel > Security > Certificate > Settings: assign the existing `lemonlight.duckdns.org` certificate to that portal.
3. Test before touching the router, over Tailscale: `https://lemonlight.duckdns.org:<https port>/` must show the passcode page with a padlock, and after sign-in the cookie must be marked Secure (I give the exact check).
4. Remove or keep the plain HTTP portal for home use (Raymond's choice); it must **not** be forwarded.
5. Raymond adds one port-forwarding rule on the router for the HTTPS port only.
6. Test from a phone on mobile data with Tailscale off: passcode page, sign in, play, record arrives.

What a stranger sees then: only the passcode page. Five wrong tries lock that address out for 15 minutes.

## Stage 9: write it down
I fill in the notes file from section 8 of the NAS brief (what it is for, how it runs, where files and data are, how it is reached, who can use it, backup, what to look after, what to do if it stops), plus the new rows for the "What runs on it" and "Ports in use" tables.

## Updating the site later
1. Download the new ZIP from GitHub.
2. Copy `index.html`, `css`, `js`, `tools`, `quiz` over `site/`; copy `server/lib` and `server/public` over `lib/` and `public/` only if they changed. Never touch `data/` or `private/`.
3. Reload a page and check the footer version number has gone up.

## Undoing it
Disable or delete the `sciencelab` service and portal in Web Station, delete the `php84-sciencelab` profile, remove the router rule if one was added, and delete `/volume2/web/sciencelab` (copy `data/` out first if the records are wanted). Nothing else on the NAS is changed by this plan.

## Not touched
The `networth` site and its PHP profile, `/volume2/apps/networth`, `outlook-sync`, KennPSLE, Jellyfin, Firefox, and every existing port.

## How we know it worked
1. Stage 4's seven address checks give the expected codes.
2. A stranger's browser gets only the passcode page; the family passcode opens the site; the parent passcode is needed for the report and answer sheet.
3. Ten answers played on one device appear as ten lines in that boy's file and in the Parent Report on another device.
4. An answer made with the NAS unreachable arrives after reconnecting.
5. After Stage 8: the padlock shows, and the whole flow works from mobile data.
