# Housekeeping Report

Housekeeping Report is an Unraid plugin that lists what old apps, shares and virtual machines left behind on your server. It only reports. It never deletes or changes any of the things it finds.

**Contents:** [What it looks for](#what-it-looks-for) · [How it decides](#how-it-decides) · [What has been tested](#what-has-been-tested) · [Requirements](#requirements) · [Installation](#installation) · [Using it](#using-it) · [Settings](#settings) · [Troubleshooting](#troubleshooting) · [Updating and removing](#updating-and-removing) · [Development](#development) · [License](#license)

## What it looks for

| Part | What is listed |
| --- | --- |
| Scheduled jobs | Cron entries whose program or user script no longer exists. These fail without telling anyone |
| Share settings | Settings files of shares that no longer exist |
| Docker networks | Custom networks that no container is attached to |
| Docker volumes | Volumes that no container uses. Unnamed ones are grouped together, as there can be many |
| Docker images | Images that no container uses, with the space that only they take up |
| Appdata folders | Folders in your default appdata location that no container uses |
| VM folders | Folders and ZFS datasets in your VM storage location that belong to no virtual machine |

Every line says why it is there, and every part has a short note on how to clean it up yourself.

## How it decides

**Stopped containers count as in use.** A fallback container you keep stopped keeps its image, volumes, network and appdata folder off the list. The same goes for virtual machines that are shut down.

**If it can't see everything, it lists nothing.** When Docker doesn't answer, or gives only part of the containers, every part that depends on it says "could not check" instead of calling things in use leftovers. When the array is stopped, or Docker or virtual machines are turned off, the parts that need them say "not checked".

**Some things are left out on purpose:**

- Networks that Docker or Unraid makes itself, such as `bridge` and `br0`.
- Appdata folders named in a user script, a scheduled job, the `go` file or another plugin's settings. A tool that only a script uses looks unused to Docker. The report names these folders and what mentions them.
- Appdata folders with the same name as an installed plugin, as some plugins keep their data there.
- Scheduled jobs that test whether their program exists before starting it.
- Scheduled jobs that point to `/mnt/disks` or `/mnt/remotes`, where a drive may just be unplugged.

**It stays off the array.** Folder sizes are only measured on pools. If your appdata or VM location is on the array, listing it can still spin up a disk.

A line in the report is a hint, not proof. Something outside Docker and Unraid may still use a folder, so look inside before you delete anything.

## What has been tested

This is a young plugin. A first check on a real Unraid 7.4.0 server with more than 40 containers worked for everything but VM folders. It also listed the data folder of an installed plugin as unused. Both are fixed since 2026.12.30a, and those fixes have only been tested in a sandbox.

| Part | Testing so far |
| --- | --- |
| Docker networks, volumes and images | On a real server, and against a real Docker, with running and stopped containers |
| Scheduled jobs, share settings, appdata folders | On a real server, and against made-up files in the format Unraid uses |
| VM folders and ZFS datasets | Only against stand-ins for `virsh` and `zfs` |
| Notifications | Only that Unraid's notify script is called with the right text |
| Installing | On a real server |
| Updating and removing | With a copy of the installer's behavior, not in Unraid itself |

## Requirements

- Unraid 6.12 or newer.
- Nothing else. Parts for features you don't use are skipped.

## Installation

In Unraid, open **Plugins**, then **Install Plugin**, enter this address and install:

```
https://raw.githubusercontent.com/nathan1x/housekeeping-report/main/housekeeping.report.plg
```

## Using it

Open **Settings**, then **Housekeeping Report** under User Utilities. The first visit runs a check. After that the page shows the last report, and **Check now** makes a new one. The last report is kept in memory, so it is gone after a reboot.

Press **Keep** beside something you want to keep. It moves to **Kept on purpose** at the bottom and no longer counts, in the report or in notifications. **List again** undoes that.

To see the report in the Unraid terminal:

```bash
php /usr/local/emhttp/plugins/housekeeping.report/engine.php check
```

## Settings

| Setting | Default | What it does |
| --- | --- | --- |
| Check on a schedule | No | Every day, every week, or on the 1st of the month |
| Day | Saturday | The day of a weekly check |
| Time | 10:20 | Pick a time away from container updates and backups, which can make things look unused for a moment |
| Notify | Only when something new turns up | Or after every scheduled check |

A scheduled check sends a short summary through Unraid's own notifications, such as "12 leftovers found". It is a normal notice. If a part could not be checked, it is a warning. Unraid's notification settings decide where each level goes.

## Troubleshooting

### Something in use is on the list

Press **Keep** beside it. If a container or virtual machine uses it, please open an issue and say which kind of thing it is.

### A part says "could not check"

The line below it gives the reason. For Docker, check that the Docker tab still opens. If containers were being updated at that moment, wait a minute and press **Check now**.

### The report says that a location does not exist

Unraid's setting for VM storage or appdata names a pool that was renamed or removed. The report then looks for the share of the same name under `/mnt/user` and tells you. Correct the setting in **Settings**, **VM Manager** or **Docker**.

### A removed user script is still scheduled

Open **Settings**, **User Scripts** and press **Apply**. That writes the schedule again with only the scripts that exist.

## Updating and removing

New versions arrive through Unraid itself: open **Plugins** and press **Check for Updates**. An update keeps your settings.

Removing the plugin also removes its settings, its schedule and the list of things you chose to keep.

## Development

| Path | What it is |
| --- | --- |
| `src/engine.php` | The checks, the report, the schedule and the notification |
| `src/HousekeepingReport.page`, `src/action.php` | The page and what its buttons call |
| `src/started.sh` | Runs when the array starts, so that the schedule survives a reboot |
| `src/default.cfg` | The default settings |
| `build.sh` | Packs `src/` into the plugin file |
| `housekeeping.report.plg` | The built plugin, which holds every file itself |

Build with a version of your choice, or leave it out to use today's date:

```bash
./build.sh 2026.12.30a
```

There are two sets of tests:

- `tests/unit.sh` runs every check against a real Docker and made-up Unraid files. It needs root, Docker and PHP, and removes the Docker objects it makes.
- `tests/install.sh` installs, updates and removes the built plugin in a private namespace. It needs root and PHP.

## License

Housekeeping Report is released under the [MIT License](LICENSE). You may use, change and share it, as long as the copyright notice stays with it.
