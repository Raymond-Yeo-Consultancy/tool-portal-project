# Running Primary Science Lab on a home server (Synology NAS)

This folder adds a login and a shared record of the boys' answers when the site is hosted on a
home server with PHP (for example Synology Web Station). Without it, the site still works as
plain files and keeps records in each browser.

## What it does

- **Login.** Nothing can be seen without the family passcode. The Parent Report and the
  teacher's answer sheet also need the parent passcode (asked again after 30 minutes).
  Five wrong tries lock that device's address out for 15 minutes. A device stays signed in
  for 30 days.
- **Records.** Every answer Kenn or Max submits is saved in the browser first and then sent to
  the server, where it is added to that boy's file. If the server cannot be reached, answers
  wait on the device and are sent later. The Parent Report shows the server's records from
  any device.

## Folders on the server

```
<app folder>/                 e.g. /volume2/web/sciencelab
├── public/index.php          the ONLY web-served folder (the document root)
├── lib/gate.php, api.php     the login and the records code
├── set-passcodes.php         run by hand to set the two passcodes
├── site/                     a copy of the website: index.html, css/, js/, tools/, quiz/
├── data/                     made automatically: kenn.jsonl, max.jsonl, best.json, cleared.json
└── private/                  made automatically: passcodes.php, sessions/, backups/, attempts.json
```

Only `public/` may be the document root. `site/`, `data/`, `private/` and `lib/` sit beside it,
so nothing in them can be downloaded directly. The site is opened at
`http(s)://<server>:<port>/index.php/index.html`.

## What the web server user needs

The PHP user (`http` on Synology) needs to **read** `public/`, `lib/` and `site/`, and to
**read and write** `data/` and `private/`.

## Passcodes

Run `set-passcodes.php` yourself on the server, as the web server user so that the file it
writes can be read by PHP. It asks for each passcode twice and stores only a scrambled form in
`private/passcodes.php`. Never put a passcode in the website files, in notes or in a chat.

## Updating the site

Copy the new `index.html`, `css/`, `js/`, `tools/` and `quiz/` into `site/`, and `server/lib`
and `server/public` into place. The version number in the footer of every page (for example
"v44") shows which version a browser has loaded.

## Limits to know about

- A boy who knows how to use a browser's developer tools can read the correct answers, because
  the quiz needs them on the device to mark answers. The login keeps the answer sheet and the
  report away from casual use, not from a determined child.
- Anyone who has the family passcode can play as either boy.
- The records are plain files. Back up the `data/` folder.
