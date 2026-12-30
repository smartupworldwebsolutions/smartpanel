# SmartPanel

A fast, light control panel for your websites. It works on a Windows PC (inside WSL) and on a real Linux server, and recognises by itself where it runs.

## Install

One command, on Ubuntu or Debian (dnf systems are supported but less tested):

```bash
git clone https://github.com/smartupworldwebsolutions/smartpanel.git && bash smartpanel/install.sh
```

Run the same command again at any time to update or repair. It never overwrites your websites or databases.

**On a Windows PC:** run it in the Ubuntu (WSL) window, then open <http://127.0.0.1:8090/>. Websites live in `/mnt/wsl-sites` and open as `http://name.localhost`.

**On a server:** point a (sub)domain to the server and give it to the installer. HTTPS is automatic. Websites live in `/var/www`.

```bash
git clone https://github.com/smartupworldwebsolutions/smartpanel.git && bash smartpanel/install.sh --domain=panel.example.com
```

The first visit asks for a setup code; the installer shows where to find it.

## Updates

Every installed panel checks this repository once an hour and updates itself. A new version is tested on the machine first, and the old version comes back by itself if the panel does not answer. Switch it off on the Settings page or install with `--no-auto-update`; the **Update Panel** button always works.

## What it does

- **Websites:** add a blank site, WordPress, a Git project, a ZIP, an existing folder or a running app; HTTPS on a server
- **PHP per website:** its own version and limits; a version that breaks the site is switched back automatically
- **Apps:** about 60 free and paid apps with one click (n8n, Nextcloud, Uptime Kuma, Matomo, Odoo, Gitea, Ollama, Redis...), each with its own address, updates that go back if they fail, and backups
- **Autopilot:** scheduled backups, WordPress updates that are undone if they break the website, self-repair, and a message to your phone when something is wrong
- **Your style:** name, colours, dark, black or light theme, menu; Ctrl+K finds everything
- **Files:** file manager with editor, upload, archive and drag and drop
- **Databases:** create, phpMyAdmin and Adminer
- **Backups:** scheduled, encrypted backups that store only what changed; to this machine, SFTP, FTP, S3 or cloud drives; restore a whole website, only its files or database, or single files
- **Server:** services, logs, firewall, live memory and disk use

## Good to know

- The panel manages services and websites, so it needs `sudo` without a password. The installer asks first and writes `/etc/sudoers.d/smartpanel`; delete that file to take the rights back.
- On a PC there is no login: the panel answers only on `127.0.0.1` and refuses requests from other websites. On a server a login is required.
- Built with PHP, Python and plain JavaScript, served by Caddy. No framework, no build step.

For developers: [BLUEPRINT.md](BLUEPRINT.md) and [AI_GUIDE.md](AI_GUIDE.md). Adminer is included under its own licence (Apache 2.0 or GPL 2).

---

Developed by [SmartUp World](https://smartupworld.com/), a web development and SEO company from Dhaka, Bangladesh. Built with the help of [Claude](https://claude.com/product/overview) by [Anthropic](https://www.anthropic.com/). SmartPanel is an independent project; Anthropic does not run or support it.
