# Hand-off brief: Primary Science Lab, and moving it on to my Synology NAS

I am Raymond. This brief hands a project over to you from a Claude Code session. You have no memory of that session, so everything you need is here or in the project files uploaded with it. Facts are marked **Confirmed** (seen and tested in the Claude Code session) or **Unknown** (not yet seen; ask me, or give me a command to check). Please do not guess.

Written 29 Nov 2026, for version **v45** of the GitHub repository `Raymond-Yeo-Consultancy/tool-portal-project`, branch `main`. It contains no passwords or keys, and you should never ask me to paste any.

## 1. What I want from you

Guide me through moving this website on to my home NAS, following the migration plan in section 8, **one stage at a time**. I run each command or DSM step myself and paste the result; you tell me whether it matches what was expected, and only then give the next step.

What you cannot do from chat, so please do not pretend to: see my NAS, run or test the site in a browser, or push changes to GitHub. If a stage shows the code needs changing, say exactly what and why, and I will take it back to Claude Code (where it can be tested) or make a small edit by hand. Any change to a CSS or JS file must raise the version number (section 3).

## 2. What the project is

"Primary Science Lab": a website of small interactive Science tools and a revision quiz for my two sons, **Kenn** and **Max**, who are in Singapore primary school (Primary 3 to 6, 2023 MOE Primary Science syllabus). Plain HTML, CSS and JavaScript, no frameworks and no build step. One exception: a small PHP part in `server/`, used only on the NAS.

**Confirmed, built and working:**

- **23 tools**, one per topic, grouped by level (P3: 4, P4: 5, P5: 6, P6: 8). The list is in `CLAUDE.md`.
- **Revision Quiz** (`quiz/index.html`): the boy chooses his name (Kenn, Max or Guest), a topic and a difficulty; 10 questions; he picks an option, can change his mind, presses **Submit**, and then sees the answer and an explanation. At least 3 of the 10 questions have a picture.
- **920 questions**: 40 per topic (30 text, 10 with pictures; easy, medium and hard).
- **Records:** every answer Kenn or Max submits is saved. Guest answers are not.
- **Parent Report** (`quiz/report.html`): topics from weakest to strongest, results by level and difficulty, every question answered wrongly with the correct answer and explanation, print, and download as a spreadsheet file.
- **Practise my mistakes:** a quiz of the questions a boy got wrong; a question leaves the list after two correct answers in a row.
- **Teacher's answer sheet** (`quiz/answers.html`): every question with its answer.
- **Light and dark theme**, and phone, tablet and desktop layouts.
- **Home-server part** (`server/`): a login and a shared place to save the records. Described in section 5.

## 3. Where things are in the files

```
index.html                  home page
css/style.css               all styles
js/theme.js                 theme switch; also shows the version ("v45") in every page footer
js/<tool>.js                one script per tool        tools/<tool>/index.html   one page per tool
quiz/index.html, js/quiz.js             the quiz
quiz/report.html, js/report.js          the Parent Report
quiz/answers.html, js/answers.js        the teacher's answer sheet and the automatic question checks
js/players.js               the pupils' names (Kenn, Max)
js/store.js                 saving: best scores and answer records; talks to the NAS when hosted there
js/pictures.js              draws the pictures in quiz questions
js/questions/index.js       list of quiz topics;  js/questions/<tool>.js  the questions
server/public/index.php     NAS only: the single web-served file
server/lib/gate.php         NAS only: login and file serving
server/lib/api.php          NAS only: saving and reading records
server/set-passcodes.php    NAS only: run by hand to set the passcodes
server/README.md            how the NAS part works
server/MIGRATION.md         the migration plan (same as section 8 below)
CLAUDE.md                   the project's rules and structure
```

**Version number:** every page loads its CSS and JS with `?v=45` on the end, and the footer of every page shows "v45". When any CSS or JS file changes, that number must be raised in every HTML page, so I can see the new files have loaded.

## 4. How it has been tested

**Confirmed (in the Claude Code session, in the Chromium browser, on a test machine, not on my NAS):**

- **Quiz test, 92 checks**, passing both as plain files on a simple web server and behind the login: quiz rules, Submit, records per boy, the report's numbers against a scripted tally, the spreadsheet file, practice quizzes, phone widths, blocked storage.
- **Server test, 89 checks**, against PHP 8.3's built-in test server standing in for the NAS: a stranger gets only the passcode page; lock-out; parent-only pages; two devices; offline then back online; no duplicates; forged records refused; clearing with a backup; a simulated full disk.
- **Question accuracy:** every question was answered by an independent reviewer that could not see the answers, and all matched the key. The questions have **not** been checked against the official MOE syllabus by a teacher.
- **Independent security test** of the server part (about 1,900 requests): nothing was reachable without the family passcode. It found weaknesses for someone who already has the family passcode; these were fixed (section 6 lists what remains).

**Unknown, not tested anywhere yet:**

- Anything on the real NAS.
- Whether the NAS's web server (Nginx under Web Station) passes addresses such as `/index.php/quiz/index.html` through to PHP. The whole site depends on this. Stage 4 tests it.
- Which address the NAS reports for a visitor (the lock-out counts wrong tries per address). Stage 5 checks it.
- HTTPS on a new port with my existing certificate.
- PHP 8.4 (my NAS) rather than 8.3 (the test).
- Real iPads, phones, Safari and Firefox, and a real printer.
- The security fixes were re-tested by the same session that wrote them. The independent tester has not attacked the fixed version.

## 5. How the NAS part works

- **Only `public/` is web-served.** The website itself (`site/`), the records (`data/`), the passcodes and sessions (`private/`) and the code (`lib/`) sit beside it, so they cannot be downloaded directly. Every request goes to `public/index.php`, which hands it to `lib/gate.php`.
- **Addresses** look like `http://<NAS>:<port>/index.php/index.html` and `.../index.php/quiz/index.html`.
- **Login:** without the family passcode, only a passcode page (HTTP 401). The Parent Report and answer sheet (`quiz/report.html`, `quiz/answers.html`, `js/report.js`, `js/answers.js`) and "clear a record" also need the parent passcode, which lasts 30 minutes. A device stays signed in for 30 days.
- **Wrong tries:** 5 wrong tries from an address lock it out for 15 minutes (the 6th try is refused, even if right). The parent passcode allows 20 wrong tries a day in total.
- **Passcodes** are set by running `set-passcodes.php` on the NAS. Each must be at least 12 characters, and they must differ. Only a scrambled form is stored, in `private/passcodes.php`.
- **Records:** each answer is saved in the browser, then sent to the NAS and added as one line to `data/kenn.jsonl` or `data/max.jsonl`. If the NAS cannot be reached, answers wait on the device and are sent later. The same answer sent twice is stored once. Best scores are in `data/best.json`.
- **Clearing a boy's record** (parent only) first copies it to `private/backups/`.
- **Without the NAS** (opened as plain files, or on GitHub) the site still works and saves in the browser only.

## 6. Limits I have accepted

- Anyone with the **family passcode** can read both boys' answer records and add answers under either name, because the quiz itself must do that. They cannot delete or change saved answers, open the report or the answer sheet, or clear a record without the parent passcode.
- A boy who knows a browser's developer tools can read the correct answers, because the quiz needs them on the device to mark his answers.
- The lock-out is per network address. If the NAS shows every visitor as the same address, one person's wrong guesses could lock new devices out for 15 minutes; devices already signed in keep working.
- On the public internet it must be HTTPS, or the passcodes travel readable.
- Answers the boys already saved in a browser from the GitHub version do **not** move to the NAS, because browser storage is tied to the site's address.
- Each boy's record holds up to 30,000 answers, and takes at most 1,500 new answers a day.

## 7. My NAS, and my rules for working on it

**Confirmed facts (from my own NAS notes):**

| Item | Value |
|---|---|
| Model | Synology DS420+ (Intel Celeron J4025, x86_64), DSM 7.3, hostname `YeoFamilySGP` |
| Internet name | `lemonlight.duckdns.org` (DuckDNS), with a Let's Encrypt certificate on the NAS |
| Tailscale address | `100.90.66.0` |
| SSH | Port 50909. From my Windows laptop: `ssh nas`. `sudo` asks for my DSM password, which I type myself |
| Web shared folder | `/volume2/web`, one sub-folder per site. Mapped on my laptop as `Y:` |
| Other shares | `/volume2/apps` (hidden; supporting files), `docker` (mapped `W:`) |
| How PHP runs | Web Station, Nginx + PHP 8.4, as the DSM user `http` (group `http`) |
| Existing example | Net Worth Tracker: Web Station, profile `php84-networth`, document root `web/networth/public`, at `https://lemonlight.duckdns.org:899` |
| Ports taken | 80, 443, 444 (old; avoid), 899, 5000, 5001, 6080, 50909. The list is incomplete |
| Secrets | Kept in Bitwarden |

Writes over the mapped drives sometimes do not stick the first time, so a file is read back after writing.

**Unknown:** memory and free disk; the NAS's home address; the ports used by Jellyfin, KennPSLE and Firefox; which ports the router forwards; how DuckDNS is updated; whether the certificate renews by itself; which shared folders are backed up; the exact name of the PHP 8.4 command; whether the Apache package is installed.

**My rules:**

1. Discuss before changing anything. Give me the plan and the choices first.
2. Simple over clever. Do not build for needs I have not stated.
3. Ask before opening a port, changing router, firewall or DSM settings, or deleting anything.
4. No secrets in web-served folders, in code or in notes. Never ask me to paste a password, token or key. Tell me where to put it myself.
5. Do not disturb what is running: no reusing the ports above, and no changes to the `networth` site, its PHP profile, `/volume2/apps/networth`, the `outlook-sync` project, KennPSLE, Jellyfin or Firefox.
6. One step at a time. Give exact commands or exact DSM clicks, say what output to expect, and wait for me to paste the result.
7. Back up before changing an existing file.
8. Plain language. Say what a part does, not just its name.

## 8. The migration plan

**Where we are: nothing has been done on the NAS yet. Stage 0 has not been run.** Start there.

### What ends up where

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

### Stage 0: read-only checks (Raymond, on the NAS)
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

### Stage 1: copy the files to the NAS (Raymond, from the Windows laptop)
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

### Stage 2: folders the app writes to, and permissions (Raymond, on the NAS)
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

### Stage 3: set the two passcodes (Raymond, on the NAS; never in chat)
```
cd /volume2/web/sciencelab
sudo -u http <php command from Stage 0> set-passcodes.php
```
It asks for the family passcode twice and the parent passcode twice (nothing shows while typing), each at least 12 characters and different from each other. Expected last line: `Saved.` Store both in Bitwarden. Check: `sudo ls -l private/passcodes.php` shows owner `http`.

### Stage 4: create the website in Web Station (Raymond, in DSM)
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

**Decision point (Unknown): does Nginx pass addresses like `/index.php/quiz/index.html` to PHP?** If the second line gives 404 or "File not found" instead of 401, it does not. Then stop; the fallback is one of: switch this site's back end to Apache (if the package is installed), or a small change in `gate.php` to take the page from a `?p=` parameter. Whichever is needed must be prepared and tested (in Claude Code) before continuing.

### Stage 5: first sign-in and checks at home
1. In a browser open `http://100.90.66.0:<port>/`. Expected: the passcode page only.
2. Type one wrong passcode, then check what address the NAS records for the laptop:
   ```
   sudo cat /volume2/web/sciencelab/private/attempts.json
   ```
   Expected: an entry with the laptop's own address. If it shows the NAS's or a proxy's address instead, every visitor looks the same to the lock-out, and the code must be adjusted before the site goes public.
3. Type the family passcode. Expected: the home page, with **v45** in the footer.
4. Play a quiz as Kenn, then:
   ```
   sudo wc -l /volume2/web/sciencelab/data/kenn.jsonl
   ```
   Expected: 10 lines (one per answer). The quiz page says "Your answers are saved on the family server."
5. Open the Parent Report. Expected: it asks for the parent passcode, then shows Kenn's 10 answers.
6. On a second device: sign in, choose Kenn. Expected: the same best score and mistakes.

### Stage 6: the boys' devices
- On each device, at home: open the address, type the family passcode once (it lasts 30 days), add to the home screen.
- Any answers already saved on a device from the GitHub version are **not** carried over automatically, because browser storage is tied to the site address. If they matter, download the spreadsheet file from the old Parent Report first; otherwise the record starts fresh on the NAS.
- Away from home the device needs Tailscale switched on until Stage 8 is done. With no connection, answers wait on the device and are sent when it next reaches the NAS.

### Stage 7: backup (Raymond)
The records are `/volume2/web/sciencelab/data` and the clear-backups are in `private/backups`. Which shared folders Hyper Backup covers is Unknown; check that the `web` share is included, or add it. Nothing else on the NAS needs backing up for this app (the site files are in GitHub).

### Stage 8: going public (only when Raymond says so)
1. Web Station: add an HTTPS portal for the site on the second free port.
2. DSM > Control Panel > Security > Certificate > Settings: assign the existing `lemonlight.duckdns.org` certificate to that portal.
3. Test before touching the router, over Tailscale: `https://lemonlight.duckdns.org:<https port>/` must show the passcode page with a padlock, and after sign-in the cookie must be marked Secure (in the browser: developer tools > Application > Cookies; the cookie named `psl` must show Secure ticked).
4. Remove or keep the plain HTTP portal for home use (Raymond's choice); it must **not** be forwarded.
5. Raymond adds one port-forwarding rule on the router for the HTTPS port only.
6. Test from a phone on mobile data with Tailscale off: passcode page, sign in, play, record arrives.

What a stranger sees then: only the passcode page. Five wrong tries lock that address out for 15 minutes.

### Stage 9: write it down
Fill in the notes file in section 9 below, and give me the new rows for my "What runs on it" and "Ports in use" tables.

### Updating the site later
1. Download the new ZIP from GitHub.
2. Copy `index.html`, `css`, `js`, `tools`, `quiz` over `site/`; copy `server/lib` and `server/public` over `lib/` and `public/` only if they changed. Never touch `data/` or `private/`.
3. Reload a page and check the footer version number has gone up.

### Undoing it
Disable or delete the `sciencelab` service and portal in Web Station, delete the `php84-sciencelab` profile, remove the router rule if one was added, and delete `/volume2/web/sciencelab` (copy `data/` out first if the records are wanted). Nothing else on the NAS is changed by this plan.

### Not touched
The `networth` site and its PHP profile, `/volume2/apps/networth`, `outlook-sync`, KennPSLE, Jellyfin, Firefox, and every existing port.

### How we know it worked
1. Stage 4's seven address checks give the expected codes.
2. A stranger's browser gets only the passcode page; the family passcode opens the site; the parent passcode is needed for the report and answer sheet.
3. Ten answers played on one device appear as ten lines in that boy's file and in the Parent Report on another device.
4. An answer made with the NAS unreachable arrives after reconnecting.
5. After Stage 8: the padlock shows, and the whole flow works from mobile data.

## 9. When it is working: the notes file

I keep one notes file per app (plain Markdown, no secrets). Finish by giving me this, filled in:

```
# Primary Science Lab

**What it is for:**
**How it runs:** (Web Station / Container Manager / a Synology package / a scheduled task)
**Where its files are:**
**Where its data is:**
**How it is reached:** (address and port; inside the home only, or from the internet)
**Who can use it:**
**What it depends on outside the NAS:**
**How it is backed up:**
**What to look after:**
**If it stops working:**
**To confirm:**
```

## 10. First message to send me

Confirm you have read this brief, tell me in two or three lines what you understand the job to be, and then give me Stage 0.
