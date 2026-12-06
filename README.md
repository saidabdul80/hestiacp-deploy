# HestiaCP Deploy: Git Deployment and Process Management

HestiaCP Deploy provides Hestia Control Panel plugins for Git deployment, background process management, and cron scheduling. Deploy Laravel, Symfony, WordPress, Next.js, Nuxt, Node.js, and static websites directly from the HestiaCP dashboard.

Bring Laravel Forge-style workflows to HestiaCP with deploy-on-push webhooks, editable deployment scripts, environment management, and optional release-based deployments with rollback. This repository includes the **Sites** and **Processes** plugins.

**Requires [HestiaCP Pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable). Install it before installing either plugin.** Pluginable provides the hooks, custom pages, and command integration these plugins use.

## Included plugins

| Plugin | Purpose | Where to find it |
| --- | --- | --- |
| [Sites](hcpp-sites/) | Deploy and manage PHP, Node.js, and static websites. | **WEB → Sites** |
| [Processes](hcpp-processes/) | Manage background workers and scheduled commands. | **WEB → Processes** or **CRON → Processes** |

Each Hestia user manages their own web domains. Deployment scripts and application processes run as the owning Hestia user.

### Sites

- Create a new Hestia web domain or manage an existing one.
- Deploy from Git repositories over SSH or HTTPS, including private repositories using an SSH deploy key.
- Choose a branch, switch branches, and deploy with one click.
- Edit deployment scripts and environment files from the panel.
- Enable **Quick deploy** to deploy on push through GitHub, GitLab, Bitbucket, or Gitea webhooks.
- View deployment history, status, and logs. Deployments run in the background, with overlapping requests queued per site.
- Use optional release-based deployments: build in a new release folder, switch after the deploy script succeeds, share persistent files, and activate a retained release to roll back.
- Run Node.js servers through Supervisor with an Nginx reverse proxy, application logs, and start, stop, and restart controls.
- Select installed PHP or Node.js versions, optionally create a database, prepare environment settings, and request a Let's Encrypt certificate when adding a site.

Built-in project types include Laravel, Symfony, WordPress, PHP, Next.js, Nuxt, Node.js applications, static builds such as React/Vue/Vite, static HTML, and custom projects. Next.js and Nuxt support both Node server and static output modes.

### Processes

- Create and manage Supervisor background processes for a site's working directory.
- Use presets for Laravel queue workers, Horizon, Reverb, and Pulse, or supply a custom command.
- Start, stop, restart, edit, or delete processes and view or clear their logs.
- Configure automatic startup, multiple worker copies, and the time allowed for a process to stop.
- Schedule Laravel's `artisan schedule:run` or custom commands using frequency presets or a cron expression.
- Run scheduled jobs on demand, suspend or resume them, and delete them. Schedules use Hestia's native cron jobs and also appear in its **CRON** tab.

## Requirements

- HestiaCP with **HestiaCP Pluginable installed and working**. See the [upstream requirements and installation guide](https://github.com/virtuosoft-dev/hestiacp-pluginable#installation) for supported HestiaCP and OS versions.
- Root or `sudo` access to install plugins on the server.
- For PHP sites: Hestia's Nginx + Apache + PHP-FPM setup and the PHP version/extensions your application needs.
- For Composer-based deployments: Composer at `/usr/local/bin/composer`.
- For Node.js applications or frontend builds: Node.js and npm. Sites can use system Node.js or versions installed under `/opt/nvm/versions/node/`.
- For database creation: the relevant MySQL/MariaDB or PostgreSQL service configured in Hestia.

The plugin install scripts install Supervisor if needed and enable its service. The Sites installer also installs Git if needed and configures its Nginx proxy template and webhook endpoint. Application runtimes and Composer must be installed separately.

## Installation

1. Install **[HestiaCP Pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable#installation)** first, following its installation guide.
2. Clone or download this repository onto your Hestia server.
3. From the repository root on that server, copy the plugin folders into Hestia's plugins directory:

   ```bash
   sudo mkdir -p /usr/local/hestia/plugins
   sudo cp -R hcpp-sites hcpp-processes /usr/local/hestia/plugins/
   sudo chmod +x /usr/local/hestia/plugins/hcpp-sites/{install,uninstall} \
       /usr/local/hestia/plugins/hcpp-processes/{install,uninstall}
   ```

   You can install either plugin on its own by copying only its folder and making its `install` and `uninstall` scripts executable. Copy the individual plugin folders, so their `plugin.php` files sit directly inside `/usr/local/hestia/plugins/hcpp-sites/` and `/usr/local/hestia/plugins/hcpp-processes/`.

4. Log out of Hestia and log back in so Pluginable can run the registered installation scripts.
5. Open **WEB** and look for **Sites** and **Processes** in the toolbar. **Processes** is also available from **CRON**.

## Getting started

### Deploy a site

1. Open **WEB → Sites → New Site** and choose a new or existing domain.
2. Choose the project type, runtime, repository, branch, and web directory. For private repositories, add the displayed SSH public key to your repository host as a deploy key.
3. Choose any environment, database, or SSL options you need. The domain must point to the server before requesting a Let's Encrypt certificate.
4. Create the site, review its deploy script and environment, then deploy and follow the deployment log.
5. To deploy on push, enable **Quick deploy** and add the generated webhook URL to your repository's push webhooks using `application/json`. Your repository host must be able to reach the panel address and port. Keep the URL private: its token authorizes deployments.

For release-based deployments, enable **Zero-downtime deployments** in the site's settings and keep at least two releases to allow rollback. Shared files and database migrations are not rolled back when activating an older release.

### Add workers and schedules

Open **Processes**, choose **Add Process**, select a domain and working directory, then choose a Laravel preset or enter a command. Set the worker count and save. Use **Add Schedule** to run Laravel's scheduler or another command on a timetable.

Working directories are relative to `/home/<user>/web/<domain>/`: use `public_html` for a normal deployment or `public_html/current` for release-based deployments. Background process commands run directly through Supervisor; put shell pipelines or chained commands in a script and run that script.

## Uninstallation and stored data

Uninstall either plugin through Hestia's **Server Settings → Configure → Plugins** section provided by Pluginable.

- **Sites** stops its managed Node.js applications and removes its proxy configuration and webhook endpoint. Site files and stored definitions are kept.
- **Processes** stops and removes its managed Supervisor programs. Stored process definitions are kept, and schedules remain Hestia cron jobs.

Definitions are stored in `/usr/local/hestia/data/hcpp/sites/` and `/usr/local/hestia/data/hcpp/processes/`. Reinstalling a plugin rebuilds its managed configuration from the saved definitions.

## Acknowledgements

These plugins build on [HestiaCP Pluginable by Virtuosoft](https://github.com/virtuosoft-dev/hestiacp-pluginable), which makes extending the Hestia control panel possible.
