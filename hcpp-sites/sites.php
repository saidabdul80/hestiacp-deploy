<?php
/**
 * Sites plugin for HestiaCP Pluginable: Forge-style site management.
 *
 * A "site" is one of a Hestia user's web domains that this plugin manages. Its code lives in
 * /home/<user>/web/<domain>/public_html (usually a git checkout); the web server serves a folder
 * inside it (public, out, dist ...). Three runtimes:
 *   php    - Apache + PHP-FPM, Hestia backend template chosen per site (PHP version).
 *   static - no PHP (backend template no-php), files served from the web folder.
 *   node   - a Node server (Next.js, Nuxt, Express ...) run by supervisor as the user on a
 *            private port, with nginx proxying the domain to it (proxy template SitesNode).
 *
 * Site definitions are kept in /usr/local/hestia/data/hcpp/sites/<user>.json (root only),
 * deployment logs in /usr/local/hestia/data/hcpp/sites/logs/<user>/<domain>/<id>.log.
 *
 * Deployments run in the background, as the site's Hestia user, never as root:
 *   v-invoke-plugin sites_deploy <user> <domain>  queues one and starts
 *   v-invoke-plugin sites_run_job <user> <domain> <id> (detached), which runs the deploy script.
 * One deployment runs per site at a time; a request during one is queued and waits for it.
 *
 * Zero-downtime sites (optional, per site) keep this layout in public_html:
 *   .repo.git/          bare cache of the repository, fetched on every deployment
 *   releases/<YmdHis>/  one checkout per deployment, built by the deploy script
 *   shared/             files kept between releases (.env, storage ...), linked into each release
 *   current -> releases/<name>  switched only after the deploy script succeeds; the Hestia document
 *                       root (which Hestia stores resolved) and the Node app follow it.
 * Older releases are pruned to the number the user keeps, and can be activated again (rollback).
 *
 * All privileged work runs as root through: v-invoke-plugin sites_<action> <user> [args...]
 * The UI page passes the logged-in user; every action re-validates the user and the domain here.
 */

if ( ! class_exists( 'HcppSites' ) ) {
    class HcppSites {

        const DATA_DIR     = '/usr/local/hestia/data/hcpp/sites';
        const APP_LOG_DIR  = '/var/log/supervisor/hcpp-sites';
        const CONF_DIR     = '/etc/supervisor/conf.d';
        const NVM_DIR      = '/opt/nvm/versions/node';
        const MARKER       = '@@HCPP_SITES@@';
        const PROXY_TPL    = 'SitesNode';
        const KEEP_DEPLOYS = 20;
        const DEPLOY_TIMEOUT = 3600;
        const MAX_RELEASES = 20;
        const RELEASE_RE   = '/^\d{14}$/';
        const REPO_CACHE   = '.repo.git';
        const ZD_MARKER    = '.hcpp-releases';

        public function __construct() {
            global $hcpp;
            $hcpp->add_custom_page( 'sites', __DIR__ . '/pages/sites.php' );
            $hcpp->add_action( 'hcpp_invoke_plugin', [ $this, 'hcpp_invoke_plugin' ] );
            $hcpp->add_action( 'hcpp_list_web_xpath', [ $this, 'add_toolbar_button' ] );
            $hcpp->add_action( 'v_delete_web_domain', [ $this, 'on_delete_web_domain' ] );
            $hcpp->add_action( 'v_delete_user', [ $this, 'on_delete_user' ] );
            $hcpp->add_action( 'v_change_web_domain_proxy_tpl', [ $this, 'on_change_proxy_tpl' ] );
            $hcpp->add_action( 'v_suspend_web_domain', [ $this, 'on_suspend_web_domain' ] );
            $hcpp->add_action( 'v_unsuspend_web_domain', [ $this, 'on_unsuspend_web_domain' ] );
            $hcpp->add_action( 'v_unsuspend_domain', [ $this, 'on_unsuspend_web_domain' ] );
        }

        /* ------------------------------------------------------------------ */
        /* Site types (shared with the UI page)                                */
        /* ------------------------------------------------------------------ */

        /**
         * runtimes: allowed runtimes, first is the default. web_dir: folder served, per runtime.
         * start: start command for the node runtime. db: offer to create a database.
         */
        public static function types() {
            return [
                'laravel'   => [ 'label' => 'Laravel',   'icon' => 'fa-brands fa-laravel', 'runtimes' => [ 'php' ], 'web_dir' => [ 'php' => 'public' ], 'db' => true ],
                'symfony'   => [ 'label' => 'Symfony',   'icon' => 'fa-brands fa-symfony', 'runtimes' => [ 'php' ], 'web_dir' => [ 'php' => 'public' ], 'db' => true ],
                'wordpress' => [ 'label' => 'WordPress', 'icon' => 'fa-brands fa-wordpress', 'runtimes' => [ 'php' ], 'web_dir' => [ 'php' => '' ], 'db' => true ],
                'php'       => [ 'label' => 'PHP',       'icon' => 'fa-brands fa-php', 'runtimes' => [ 'php' ], 'web_dir' => [ 'php' => '' ], 'db' => true ],
                'nextjs'    => [ 'label' => 'Next.js',   'icon' => 'fa-solid fa-n', 'runtimes' => [ 'node', 'static' ], 'web_dir' => [ 'static' => 'out' ], 'start' => 'npm run start', 'db' => true ],
                'nuxtjs'    => [ 'label' => 'Nuxt',      'icon' => 'fa-solid fa-mountain', 'runtimes' => [ 'node', 'static' ], 'web_dir' => [ 'static' => '.output/public' ], 'start' => 'node --env-file-if-exists=.env .output/server/index.mjs', 'db' => true ],
                'node'      => [ 'label' => 'Node.js app (Express, Nest, Remix, SvelteKit, Astro SSR ...)', 'icon' => 'fa-brands fa-node-js', 'runtimes' => [ 'node' ], 'web_dir' => [], 'start' => 'npm run start', 'db' => true ],
                'spa'       => [ 'label' => 'Static build (React, Vue, Vite, Angular, Astro ...)', 'icon' => 'fa-brands fa-react', 'runtimes' => [ 'static' ], 'web_dir' => [ 'static' => 'dist' ], 'db' => false ],
                'html'      => [ 'label' => 'Static HTML', 'icon' => 'fa-brands fa-html5', 'runtimes' => [ 'static' ], 'web_dir' => [ 'static' => '' ], 'db' => false ],
                'other'     => [ 'label' => 'Other / custom', 'icon' => 'fa-solid fa-cube', 'runtimes' => [ 'php', 'static', 'node' ], 'web_dir' => [ 'php' => '', 'static' => '' ], 'start' => 'npm run start', 'db' => true ],
            ];
        }

        /** What "prepare the environment" does on the first deployment, per type ('' = nothing to prepare). */
        public static function env_prepare_text( $type ) {
            switch ( $type ) {
                case 'laravel': return 'Create .env from .env.example with APP_ENV=production, APP_DEBUG=false, APP_URL and a new APP_KEY';
                case 'symfony': return 'Create .env.local with APP_ENV=prod and a new APP_SECRET';
                case 'wordpress':
                case 'html':    return '';
                default:        return 'Create .env from .env.example';
            }
        }

        /** Where the database connection is written on the first deployment, per type. */
        public static function db_target( $type ) {
            switch ( $type ) {
                case 'symfony':   return '.env.local (DATABASE_URL)';
                case 'wordpress': return 'wp-config.php (created from wp-config-sample.php)';
                case 'laravel':
                case 'php':       return '.env (DB_CONNECTION, DB_HOST, DB_DATABASE ...)';
                default:          return '.env (DATABASE_URL)';
            }
        }

        /** Database engines Hestia runs on this server: mysql, pgsql. */
        public static function db_systems() {
            $conf = (string) @file_get_contents( '/usr/local/hestia/conf/hestia.conf' );
            $out = [];
            if ( preg_match( "/^DB_SYSTEM='([^']*)'/m", $conf, $m ) ) {
                foreach ( explode( ',', $m[1] ) as $t ) {
                    if ( in_array( $t, [ 'mysql', 'pgsql' ], true ) ) $out[] = $t;
                }
            }
            return $out;
        }

        /** Files and folders kept between zero-downtime releases (linked into every release from shared/). */
        public static function default_shared( $type ) {
            switch ( $type ) {
                case 'laravel':   return [ '.env', 'storage' ];
                case 'symfony':   return [ '.env.local', 'var/log' ];
                case 'wordpress': return [ 'wp-config.php', 'wp-content/uploads' ];
                case 'html':      return [];
                default:          return [ '.env' ];
            }
        }

        public static function runtime_labels() {
            return [ 'php' => 'PHP (Apache + PHP-FPM)', 'static' => 'Static files (no PHP)', 'node' => 'Node server (SSR)' ];
        }

        /**
         * The deploy script a new site starts with. Variables are set by the runner, see user_env().
         * With zero-downtime releases the code is already checked out in the new release ($SITE_PATH).
         */
        public static function default_script( $type, $runtime, $has_repo, $zero_downtime = false ) {
            $s = "cd \$SITE_PATH\n\n";
            if ( $has_repo && ! $zero_downtime ) {
                $s .= "echo \"==> Updating code (\$SITE_BRANCH)\"\n";
                $s .= "git fetch origin \$SITE_BRANCH\n";
                $s .= "git reset --hard origin/\$SITE_BRANCH\n\n";
            }
            $composer = "if [ -f composer.json ]; then\n    echo \"==> Composer install\"\n    \$SITE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader\nfi\n\n";
            $npm_build = function ( $script ) {
                return "if [ -f package.json ]; then\n    echo \"==> npm install\"\n    if [ -f package-lock.json ]; then npm ci; else npm install; fi\n    echo \"==> npm run $script\"\n    npm run $script\nfi\n\n";
            };
            switch ( $type ) {
                case 'laravel':
                    $s .= $composer;
                    $s .= "if [ ! -f .env ] && [ -f .env.example ]; then\n    echo \"==> Creating .env from .env.example (edit it under Environment)\"\n    cp .env.example .env\nfi\n";
                    $s .= "if [ -f .env ] && ! grep -qE '^APP_KEY=.+' .env; then\n    echo \"==> Generating APP_KEY\"\n    \$SITE_PHP artisan key:generate --force\nfi\n\n";
                    $s .= "if [ -f package.json ]; then\n    echo \"==> Building frontend assets\"\n    if [ -f package-lock.json ]; then npm ci; else npm install; fi\n    npm run build\nfi\n\n";
                    $s .= "echo \"==> Migrating and caching\"\n";
                    $s .= "\$SITE_PHP artisan migrate --force\n";
                    $s .= "\$SITE_PHP artisan storage:link 2>/dev/null || true\n";
                    $s .= "\$SITE_PHP artisan optimize:clear\n";
                    $s .= "\$SITE_PHP artisan optimize\n";
                    $s .= "\$SITE_PHP artisan queue:restart\n";
                    break;
                case 'symfony':
                    $s .= "export APP_ENV=prod\n\n" . $composer;
                    $s .= "if [ -f package.json ]; then\n    echo \"==> Building frontend assets\"\n    if [ -f package-lock.json ]; then npm ci; else npm install; fi\n    npm run build\nfi\n\n";
                    $s .= "if \$SITE_PHP bin/console list doctrine:migrations >/dev/null 2>&1; then\n    echo \"==> Running migrations\"\n    \$SITE_PHP bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration\nfi\n\n";
                    $s .= "if \$SITE_PHP bin/console list asset-map >/dev/null 2>&1; then\n    \$SITE_PHP bin/console asset-map:compile\nfi\n\n";
                    $s .= "echo \"==> Clearing cache\"\n\$SITE_PHP bin/console cache:clear\n";
                    break;
                case 'wordpress':
                case 'php':
                    $s .= $composer;
                    break;
                case 'nextjs':
                    $s .= $npm_build( 'build' );
                    break;
                case 'nuxtjs':
                    $s .= $npm_build( $runtime === 'static' ? 'generate' : 'build' );
                    break;
                case 'node':
                    $s .= "if [ -f package.json ]; then\n    echo \"==> npm install\"\n    if [ -f package-lock.json ]; then npm ci; else npm install; fi\n    npm run build --if-present\nfi\n";
                    break;
                case 'spa':
                    $s .= $npm_build( 'build' );
                    break;
                case 'other':
                    if ( $runtime === 'php' ) $s .= $composer;
                    if ( $runtime === 'node' ) $s .= "if [ -f package.json ]; then\n    echo \"==> npm install\"\n    if [ -f package-lock.json ]; then npm ci; else npm install; fi\n    npm run build --if-present\nfi\n";
                    break;
            }
            if ( $runtime === 'node' ) {
                $s .= "\n# The app is restarted automatically after a successful deployment.\n";
            }
            return rtrim( $s ) . "\n";
        }

        /** Node versions installed by nvm (newest first), e.g. v24.23.0. */
        public static function node_versions() {
            $v = [];
            foreach ( glob( self::NVM_DIR . '/v*', GLOB_ONLYDIR ) ?: [] as $d ) {
                if ( is_file( "$d/bin/node" ) ) $v[] = basename( $d );
            }
            usort( $v, function ( $a, $b ) { return version_compare( ltrim( $b, 'v' ), ltrim( $a, 'v' ) ); } );
            return $v;
        }

        /* ------------------------------------------------------------------ */
        /* UI: "Sites" button on the WEB list page                             */
        /* ------------------------------------------------------------------ */

        public function add_toolbar_button( $xpath ) {
            $buttons = $xpath->query( "//div[contains(concat(' ', normalize-space(@class), ' '), ' toolbar-buttons ')]" )->item( 0 );
            if ( $buttons ) {
                $doc = $xpath->document;
                $a = $doc->createElement( 'a' );
                $a->setAttribute( 'href', '/list/web/?p=sites' );
                $a->setAttribute( 'class', 'button button-secondary' );
                $a->setAttribute( 'title', 'Sites: deploy from git, branches, deploy scripts' );
                $i = $doc->createElement( 'i' );
                $i->setAttribute( 'class', 'fas fa-rocket icon-blue' );
                $a->appendChild( $i );
                $a->appendChild( $doc->createTextNode( 'Sites' ) );
                $buttons->appendChild( $a );
            }
            return $xpath;
        }

        /* ------------------------------------------------------------------ */
        /* Hestia command hooks (run before the command)                       */
        /* ------------------------------------------------------------------ */

        public function on_delete_web_domain( $args ) {
            try {
                [ $user, $domain ] = [ $args[0] ?? '', $args[1] ?? '' ];
                if ( $this->valid_user_name( $user ) && $this->valid_domain( $domain ) && is_file( $this->data_file( $user ) ) ) {
                    $this->with_lock( $user, function () use ( $user, $domain ) {
                        $data = $this->load( $user );
                        if ( isset( $data['sites'][ $domain ] ) ) {
                            $this->teardown( $user, $domain, $data['sites'][ $domain ], true );
                            unset( $data['sites'][ $domain ] );
                        }
                        unset( $data['ignored'][ $domain ] );
                        $this->store( $user, $data );
                    } );
                }
            } catch ( Throwable $e ) {
                global $hcpp;
                $hcpp->log( 'sites on_delete_web_domain: ' . $e->getMessage() );
            }
            return $args;
        }

        public function on_delete_user( $args ) {
            try {
                $user = $args[0] ?? '';
                if ( $this->valid_user_name( $user ) && is_file( $this->data_file( $user ) ) ) {
                    $data = $this->load( $user );
                    foreach ( $data['sites'] as $domain => $site ) {
                        $this->teardown( $user, $domain, $site, true );
                    }
                    @unlink( $this->data_file( $user ) );
                    exec( 'rm -rf ' . escapeshellarg( self::DATA_DIR . "/logs/$user" ) . ' ' . escapeshellarg( self::APP_LOG_DIR . "/$user" ) );
                }
            } catch ( Throwable $e ) {
                global $hcpp;
                $hcpp->log( 'sites on_delete_user: ' . $e->getMessage() );
            }
            return $args;
        }

        /**
         * Our nginx include holds "location /", which only the SitesNode proxy template leaves free.
         * When a domain moves to another proxy template (also by hand in Hestia), remove the include
         * first, or nginx would refuse the duplicate location. Moving back restores it.
         */
        public function on_change_proxy_tpl( $args ) {
            try {
                [ $user, $domain, $tpl ] = [ $args[0] ?? '', $args[1] ?? '', $args[2] ?? '' ];
                if ( ! $this->valid_user_name( $user ) || ! $this->valid_domain( $domain ) ) return $args;
                if ( $tpl !== self::PROXY_TPL ) {
                    $this->delete_nginx_files( $user, $domain );
                } elseif ( is_file( $this->data_file( $user ) ) ) {
                    $site = $this->load( $user )['sites'][ $domain ] ?? null;
                    if ( $site && $site['runtime'] === 'node' ) {
                        $this->write_nginx_files( $user, $domain );
                    }
                }
            } catch ( Throwable $e ) {
                global $hcpp;
                $hcpp->log( 'sites on_change_proxy_tpl: ' . $e->getMessage() );
            }
            return $args;
        }

        public function on_suspend_web_domain( $args ) {
            try {
                [ $user, $domain ] = [ $args[0] ?? '', $args[1] ?? '' ];
                if ( $this->valid_user_name( $user ) && is_file( $this->data_file( $user ) ) ) {
                    $site = $this->load( $user )['sites'][ $domain ] ?? null;
                    if ( $site && $site['runtime'] === 'node' ) {
                        $this->supervisorctl( [ 'stop', $this->program( $user, $site['id'] ) ] );
                    }
                }
            } catch ( Throwable $e ) {
            }
            return $args;
        }

        public function on_unsuspend_web_domain( $args ) {
            try {
                [ $user, $domain ] = [ $args[0] ?? '', $args[1] ?? '' ];
                if ( $this->valid_user_name( $user ) && is_file( $this->data_file( $user ) ) ) {
                    $site = $this->load( $user )['sites'][ $domain ] ?? null;
                    if ( $site && $site['runtime'] === 'node' && ! empty( $site['started'] ) ) {
                        $this->supervisorctl( [ 'start', $this->program( $user, $site['id'] ) ] );
                    }
                }
            } catch ( Throwable $e ) {
            }
            return $args;
        }

        /* ------------------------------------------------------------------ */
        /* Privileged entry point                                              */
        /* ------------------------------------------------------------------ */

        public function hcpp_invoke_plugin( $args ) {
            if ( ! isset( $args[0] ) || strpos( $args[0], 'sites_' ) !== 0 ) {
                return $args;
            }
            $user = $args[1] ?? '';
            $domain = $args[2] ?? '';
            try {
                $this->assert_user( $user );
                switch ( $args[0] ) {
                    case 'sites_list':
                        $out = $this->list_sites( $user );
                        break;
                    case 'sites_get':
                        $out = $this->get_site( $user, $this->assert_domain( $user, $domain ) );
                        break;
                    case 'sites_create':
                        $out = $this->create_site( $user, $this->decode_payload( $args[2] ?? '' ) );
                        break;
                    case 'sites_update':
                        $out = $this->update_site( $user, $this->assert_domain( $user, $domain ), $this->decode_payload( $args[3] ?? '' ) );
                        break;
                    case 'sites_script':
                        $out = $this->save_script( $user, $this->assert_domain( $user, $domain ), $this->decode_payload( $args[3] ?? '' ) );
                        break;
                    case 'sites_remove':
                        $out = $this->remove_site( $user, $this->assert_domain( $user, $domain ) );
                        break;
                    case 'sites_branches':
                        $out = $this->remote_branches( $user, $this->assert_domain( $user, $domain ) );
                        break;
                    case 'sites_switch_branch':
                        $out = $this->switch_branch( $user, $this->assert_domain( $user, $domain ), (string) ( $args[3] ?? '' ), ! empty( $args[4] ) );
                        break;
                    case 'sites_deploy':
                        $out = $this->queue_deploy( $user, $this->assert_domain( $user, $domain ), 'manual' );
                        break;
                    case 'sites_run_job':
                        $out = $this->run_job( $user, $this->assert_domain( $user, $domain ), (int) ( $args[3] ?? 0 ) );
                        break;
                    case 'sites_deploy_log':
                        $out = $this->deploy_log( $user, $this->assert_domain( $user, $domain ), (int) ( $args[3] ?? 0 ) );
                        break;
                    case 'sites_webhook':
                        $out = $this->webhook( $user, $this->assert_domain( $user, $domain ), (string) ( $args[3] ?? '' ), (string) ( $args[4] ?? '' ) );
                        break;
                    case 'sites_activate':
                        $out = $this->activate_release( $user, $this->assert_domain( $user, $domain ), (string) ( $args[3] ?? '' ) );
                        break;
                    case 'sites_token':
                        $out = $this->regenerate_token( $user, $this->assert_domain( $user, $domain ) );
                        break;
                    case 'sites_env_get':
                        $out = $this->env_get( $user, $this->assert_domain( $user, $domain ) );
                        break;
                    case 'sites_env_save':
                        $out = $this->env_save( $user, $this->assert_domain( $user, $domain ), $this->decode_payload( $args[3] ?? '' ) );
                        break;
                    case 'sites_app_ctl':
                        $out = $this->app_ctl( $user, $this->assert_domain( $user, $domain ), (string) ( $args[3] ?? '' ) );
                        break;
                    case 'sites_app_log':
                        $out = $this->app_log( $user, $this->assert_domain( $user, $domain ) );
                        break;
                    case 'sites_deploy_key':
                        $out = $this->deploy_key( $user, ! empty( $args[2] ) );
                        break;
                    case 'sites_rebuild':
                        $out = $this->rebuild( $user );
                        break;
                    default:
                        throw new Exception( 'Unknown action.' );
                }
                echo "\n" . self::MARKER . json_encode( [ 'ok' => true, 'data' => $out ], JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
            } catch ( Throwable $e ) {
                echo "\n" . self::MARKER . json_encode( [ 'ok' => false, 'error' => $e->getMessage() ], JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
            }
            return $args;
        }

        /* ------------------------------------------------------------------ */
        /* Validation helpers                                                  */
        /* ------------------------------------------------------------------ */

        private function valid_user_name( $user ) {
            return is_string( $user ) && preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $user ) && $user !== 'root';
        }

        private function valid_domain( $domain ) {
            return is_string( $domain ) && strlen( $domain ) <= 253
                && preg_match( '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/i', $domain );
        }

        private function assert_user( $user ) {
            if ( ! $this->valid_user_name( $user ) ) {
                throw new Exception( 'Invalid user.' );
            }
            if ( ! is_file( "/usr/local/hestia/data/users/$user/user.conf" ) || posix_getpwnam( $user ) === false ) {
                throw new Exception( 'Unknown Hestia user.' );
            }
        }

        /** The domain must be one of the user's web domains. */
        private function assert_domain( $user, $domain ) {
            $domain = strtolower( (string) $domain );
            if ( ! $this->valid_domain( $domain ) || ! in_array( $domain, $this->user_domains( $user ), true ) ) {
                throw new Exception( 'That is not one of your web domains.' );
            }
            return $domain;
        }

        private function user_conf( $user ) {
            return (string) @file_get_contents( "/usr/local/hestia/data/users/$user/user.conf" );
        }

        private function user_suspended( $user ) {
            return (bool) preg_match( "/^SUSPENDED='yes'/m", $this->user_conf( $user ) );
        }

        /** Deploy scripts are shell scripts: only users Hestia lets use a shell may run them. */
        private function assert_shell( $user ) {
            if ( preg_match( "/^SHELL='(nologin|false)'/m", $this->user_conf( $user ) ) ) {
                throw new Exception( 'Deployments run shell commands as your user, so they need SSH access (a shell such as bash). Ask your administrator to enable it.' );
            }
        }

        /** The user's web domains, from Hestia's own records. */
        private function user_domains( $user ) {
            $conf = @file_get_contents( "/usr/local/hestia/data/users/$user/web.conf" );
            if ( ! is_string( $conf ) ) return [];
            preg_match_all( "/^DOMAIN='([^']+)'/m", $conf, $m );
            return $m[1];
        }

        /** One domain's Hestia record (PROXY, BACKEND, CUSTOM_DOCROOT, SSL, SUSPENDED ...). */
        private function web_record( $user, $domain ) {
            $conf = @file_get_contents( "/usr/local/hestia/data/users/$user/web.conf" );
            if ( ! is_string( $conf ) ) return [];
            foreach ( explode( "\n", $conf ) as $line ) {
                if ( strpos( $line, "DOMAIN='$domain'" ) === 0 ) {
                    preg_match_all( "/([A-Z0-9_]+)='([^']*)'/", $line, $m, PREG_SET_ORDER );
                    $r = [];
                    foreach ( $m as $kv ) $r[ $kv[1] ] = $kv[2];
                    return $r;
                }
            }
            return [];
        }

        private function site_path( $user, $domain ) {
            return "/home/$user/web/$domain/public_html";
        }

        private function is_zd( $site ) {
            return ! empty( $site['zero_downtime'] );
        }

        /**
         * Where the live code is: public_html, or public_html/current with zero-downtime releases
         * (public_html until the first release is activated, so an in-place site keeps working).
         */
        private function app_path( $user, $domain, $site ) {
            $base = $this->site_path( $user, $domain );
            return $this->is_zd( $site ) && is_link( "$base/current" ) && is_dir( "$base/current" ) ? "$base/current" : $base;
        }

        /** The release public_html/current points at, or null. */
        private function current_release( $user, $domain ) {
            $l = @readlink( $this->site_path( $user, $domain ) . '/current' );
            return is_string( $l ) && preg_match( '#^releases/(\d{14})$#', $l, $m ) ? $m[1] : null;
        }

        /** Release folder names, newest first. */
        private function list_release_names( $user, $domain ) {
            $dir = $this->site_path( $user, $domain ) . '/releases';
            if ( ! is_dir( $dir ) || is_link( $dir ) ) return [];
            $names = [];
            foreach ( scandir( $dir ) ?: [] as $n ) {
                if ( preg_match( self::RELEASE_RE, $n ) && is_dir( "$dir/$n" ) && ! is_link( "$dir/$n" ) ) $names[] = $n;
            }
            rsort( $names, SORT_STRING );
            return $names;
        }

        private function clean_web_dir( $dir ) {
            $dir = trim( (string) $dir, " \t/" );
            if ( $dir === '' ) return '';
            if ( ! preg_match( '#^[A-Za-z0-9._/-]+$#', $dir ) || preg_match( '#(^|/)\.\.?(/|$)#', $dir ) ) {
                throw new Exception( 'The web directory may only contain letters, numbers, dots, dashes, underscores and slashes.' );
            }
            return $dir;
        }

        private function clean_repo( $repo ) {
            $repo = trim( (string) $repo );
            if ( $repo === '' ) return '';
            if ( strlen( $repo ) > 500 || preg_match( '/[\s\x00-\x1F\x7F\'"`$\\\\;|&<>]/', $repo ) || $repo[0] === '-' ) {
                throw new Exception( 'The repository URL contains characters that are not allowed.' );
            }
            // git@host:owner/repo.git, ssh://, https:// (credentials in the URL are allowed for private HTTPS repos)
            if ( ! preg_match( '#^(git@[A-Za-z0-9.-]+:[A-Za-z0-9._/~-]+|(ssh|https?|git)://[^\s]+)$#', $repo ) ) {
                throw new Exception( 'Enter a git repository URL, such as git@github.com:owner/repo.git or https://github.com/owner/repo.git.' );
            }
            return $repo;
        }

        private function clean_branch( $branch ) {
            $branch = trim( (string) $branch );
            if ( $branch === '' ) return 'main';
            if ( strlen( $branch ) > 200 || $branch[0] === '-' || ! preg_match( '#^[A-Za-z0-9._/+-]+$#', $branch )
                || preg_match( '#\.\.|//|/$|\.lock$|^/|@\{#', $branch ) ) {
                throw new Exception( 'That is not a valid branch name.' );
            }
            return $branch;
        }

        private function clean_start_cmd( $cmd ) {
            $cmd = trim( (string) $cmd );
            if ( $cmd === '' ) throw new Exception( 'The start command is required for a Node server.' );
            if ( strlen( $cmd ) > 1000 || preg_match( '/[\x00-\x1F\x7F"\\\\]/', $cmd ) ) {
                throw new Exception( 'The start command must be a single line without double quotes or backslashes.' );
            }
            if ( preg_match( '/\s[;#]/', $cmd ) ) {
                throw new Exception( 'The start command cannot contain " ;" or " #". Use && to chain commands, or a package.json script.' );
            }
            return $cmd;
        }

        private function clean_script( $script ) {
            $script = str_replace( "\r\n", "\n", (string) $script );
            if ( strlen( $script ) > 64 * 1024 ) throw new Exception( 'The deploy script is too long.' );
            if ( strpos( $script, "\0" ) !== false ) throw new Exception( 'The deploy script contains invalid characters.' );
            return rtrim( $script ) . "\n";
        }

        /** Shared paths for zero-downtime releases: one relative path per line (or an array). */
        private function clean_shared( $in ) {
            $list = is_array( $in ) ? $in : preg_split( '/[\r\n,]+/', (string) $in );
            $out = [];
            foreach ( $list as $p ) {
                $p = trim( (string) $p, " \t/" );
                if ( $p === '' ) continue;
                if ( ! preg_match( '#^[A-Za-z0-9._/-]+$#', $p ) || preg_match( '#(^|/)\.\.?(/|$)#', $p ) || preg_match( '#^\.git(/|$)#', $p ) ) {
                    throw new Exception( "Shared path \"$p\" is not allowed: use paths inside the project, such as storage or .env." );
                }
                $out[ $p ] = true;
            }
            if ( count( $out ) > 30 ) throw new Exception( 'Use at most 30 shared paths.' );
            return array_keys( $out );
        }

        /** Validate the New Site database form: null when no database is wanted. */
        private function clean_db( $user, $in ) {
            if ( ! is_array( $in ) || empty( $in['create'] ) ) return null;
            $systems = self::db_systems();
            if ( ! $systems ) throw new Exception( 'No database server is installed on this server.' );
            $type = in_array( $in['type'] ?? '', $systems, true ) ? $in['type'] : $systems[0];
            $max = 31 - strlen( $user ); // Hestia adds "<user>_"; MySQL user names stop at 32 characters
            foreach ( [ 'name' => 'database name', 'user' => 'database user' ] as $k => $label ) {
                $v = strtolower( trim( (string) ( $in[ $k ] ?? '' ) ) );
                if ( strpos( $v, $user . '_' ) === 0 ) $v = substr( $v, strlen( $user ) + 1 );
                if ( ! preg_match( '/^[a-z0-9][a-z0-9_]*$/', $v ) || strlen( $v ) > max( 1, $max ) ) {
                    throw new Exception( "The $label may use lowercase letters, numbers and underscores, up to " . max( 1, $max ) . ' characters (without the ' . $user . '_ prefix).' );
                }
                $in[ $k ] = $v;
            }
            $pass = (string) ( $in['password'] ?? '' );
            if ( $pass === '' ) $pass = self::random_password();
            if ( ! preg_match( '/^[A-Za-z0-9._~-]{12,64}$/', $pass ) ) {
                throw new Exception( 'The database password must be 12-64 characters: letters, numbers, dots, dashes, underscores or ~ (so it is safe in .env files and URLs).' );
            }
            return [ 'type' => $type, 'name' => $in['name'], 'user' => $in['user'], 'password' => $pass, 'write' => ! empty( $in['write'] ) ];
        }

        public static function random_password() {
            return substr( strtr( base64_encode( random_bytes( 24 ) ), '+/=', '._-' ), 0, 24 );
        }

        /** Full connection settings for a database just created through Hestia. */
        private function db_settings( $user, $dbin ) {
            $pg = $dbin['type'] === 'pgsql';
            $db = [
                'type' => $dbin['type'], 'host' => '127.0.0.1', 'port' => $pg ? 5432 : 3306,
                'database' => "{$user}_{$dbin['name']}", 'username' => "{$user}_{$dbin['user']}", 'password' => $dbin['password'],
            ];
            if ( $pg ) {
                $ver = preg_match( '/(\d+)/', (string) @shell_exec( 'psql --version 2>/dev/null' ), $m ) ? $m[1] : '16';
                $db['url'] = "postgresql://{$db['username']}:{$db['password']}@127.0.0.1:5432/{$db['database']}?serverVersion=$ver&charset=utf8";
            } else {
                $v = trim( (string) @shell_exec( 'mysql -NBe "SELECT VERSION()" 2>/dev/null' ) );
                $ver = preg_match( '/^(\d+\.\d+\.\d+)(.*mariadb)?/i', $v, $m ) ? ( ! empty( $m[2] ) ? "{$m[1]}-MariaDB" : $m[1] ) : '8.0.32';
                $db['url'] = "mysql://{$db['username']}:{$db['password']}@127.0.0.1:3306/{$db['database']}?serverVersion=$ver&charset=utf8mb4";
            }
            return $db;
        }

        private function php_templates() {
            $t = [];
            foreach ( glob( '/usr/local/hestia/data/templates/web/php-fpm/*.tpl' ) ?: [] as $f ) {
                $n = basename( $f, '.tpl' );
                if ( $n === 'default' || preg_match( '/^PHP-\d+_\d+$/', $n ) ) $t[] = $n;
            }
            return $t;
        }

        /** The php binary matching a backend template: PHP-8_3 -> /usr/bin/php8.3, default -> /usr/bin/php. */
        private function php_bin( $tpl ) {
            if ( preg_match( '/^PHP-(\d+)_(\d+)$/', (string) $tpl, $m ) && is_file( "/usr/bin/php{$m[1]}.{$m[2]}" ) ) {
                return "/usr/bin/php{$m[1]}.{$m[2]}";
            }
            return '/usr/bin/php';
        }

        private function decode_payload( $b64 ) {
            $json = base64_decode( (string) $b64, true );
            $data = $json === false ? null : json_decode( $json, true );
            if ( ! is_array( $data ) ) {
                throw new Exception( 'Invalid request.' );
            }
            return $data;
        }

        /* ------------------------------------------------------------------ */
        /* Storage                                                             */
        /* ------------------------------------------------------------------ */

        private function data_file( $user ) {
            return self::DATA_DIR . "/$user.json";
        }

        private function load( $user ) {
            $file = $this->data_file( $user );
            $data = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
            if ( ! is_array( $data ) ) $data = [];
            $data += [ 'next_id' => 1, 'sites' => [] ];
            if ( ! is_array( $data['sites'] ) ) $data['sites'] = [];
            return $data;
        }

        private function store( $user, $data ) {
            if ( ! is_dir( self::DATA_DIR ) ) mkdir( self::DATA_DIR, 0700, true );
            $file = $this->data_file( $user );
            $tmp = $file . '.' . getmypid();
            file_put_contents( $tmp, json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) );
            chmod( $tmp, 0600 );
            rename( $tmp, $file );
        }

        /** Serialize all changes to one user's site records. */
        private function with_lock( $user, callable $fn ) {
            if ( ! is_dir( self::DATA_DIR ) ) mkdir( self::DATA_DIR, 0700, true );
            $fh = fopen( self::DATA_DIR . "/.$user.lock", 'c' );
            flock( $fh, LOCK_EX );
            try {
                return $fn();
            } finally {
                flock( $fh, LOCK_UN );
                fclose( $fh );
            }
        }

        /** Change one site record under the user lock. */
        private function update_record( $user, $domain, callable $fn ) {
            return $this->with_lock( $user, function () use ( $user, $domain, $fn ) {
                $data = $this->load( $user );
                if ( ! isset( $data['sites'][ $domain ] ) ) {
                    throw new Exception( 'That site is not managed by Sites.' );
                }
                $result = $fn( $data['sites'][ $domain ] );
                $this->store( $user, $data );
                return $result;
            } );
        }

        private function get_record( $user, $domain ) {
            $site = $this->load( $user )['sites'][ $domain ] ?? null;
            if ( ! $site ) throw new Exception( 'That site is not managed by Sites.' );
            return $site;
        }

        private function deploy_lock_file( $user, $domain ) {
            $dir = self::DATA_DIR . "/locks/$user";
            if ( ! is_dir( $dir ) ) mkdir( $dir, 0700, true );
            return "$dir/$domain.lock";
        }

        private function log_dir( $user, $domain ) {
            return self::DATA_DIR . "/logs/$user/$domain";
        }

        /* ------------------------------------------------------------------ */
        /* Running things as the user                                          */
        /* ------------------------------------------------------------------ */

        /** Environment for anything run as the user for a site (deploys, git, the Node app). */
        private function user_env( $user, $site = null, $domain = '' ) {
            $path = '/usr/local/bin:/usr/bin:/bin';
            $node = $site['node'] ?? '';
            if ( $node !== '' && is_dir( self::NVM_DIR . "/$node/bin" ) ) {
                $path = self::NVM_DIR . "/$node/bin:$path";
            }
            $env = [
                'HOME'    => "/home/$user",
                'USER'    => $user,
                'LOGNAME' => $user,
                'SHELL'   => '/bin/bash',
                'PATH'    => $path,
                'LANG'    => 'C.UTF-8',
                'GIT_TERMINAL_PROMPT' => '0',
                'GIT_SSH_COMMAND' => 'ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=20',
            ];
            if ( $site && $domain !== '' ) {
                $php = $this->php_bin( $site['php'] ?? 'default' );
                $env += [
                    'SITE_DOMAIN'   => $domain,
                    'SITE_PATH'     => $this->app_path( $user, $domain, $site ),
                    'SITE_BRANCH'   => $site['branch'],
                    'SITE_REPO'     => $site['repo'],
                    'SITE_TYPE'     => $site['type'],
                    'SITE_WEB_DIR'  => $site['web_dir'],
                    'SITE_PHP'      => $php,
                    'SITE_COMPOSER' => "$php /usr/local/bin/composer",
                    'COMPOSER_NO_INTERACTION' => '1',
                    'SITE_URL'      => ( ( $this->web_record( $user, $domain )['SSL'] ?? 'no' ) === 'yes' ? 'https' : 'http' ) . "://$domain",
                ];
                if ( ! empty( $site['db_pending'] ) ) {
                    $db = $site['db_pending'];
                    $env += [
                        'SITE_DB_TYPE' => $db['type'], 'SITE_DB_HOST' => $db['host'], 'SITE_DB_PORT' => (string) $db['port'],
                        'SITE_DB_DATABASE' => $db['database'], 'SITE_DB_USERNAME' => $db['username'], 'SITE_DB_PASSWORD' => $db['password'],
                        'SITE_DB_URL' => $db['url'],
                    ];
                }
            }
            return $env;
        }

        /**
         * Run a command as the user, without a shell. $cmd is an argument list.
         * Returns [exit code, combined output]. stdin may be a string.
         */
        private function run_as( $user, array $cmd, $env, $cwd = null, $timeout = 60, $stdin = null ) {
            $full = [ '/usr/bin/timeout', (string) $timeout, '/usr/sbin/runuser', '-u', $user, '--', '/usr/bin/env', '-i' ];
            foreach ( $env as $k => $v ) $full[] = "$k=$v";
            $full = array_merge( $full, $cmd );
            $proc = proc_open( $full, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes, $cwd ?: "/home/$user" );
            if ( ! is_resource( $proc ) ) throw new Exception( 'Could not run the command.' );
            if ( $stdin !== null ) fwrite( $pipes[0], $stdin );
            fclose( $pipes[0] );
            $out = stream_get_contents( $pipes[1] );
            fclose( $pipes[1] );
            $rc = proc_close( $proc );
            return [ $rc, rtrim( (string) $out ) ];
        }

        private function git( $user, $domain, $site, array $args, $timeout = 60 ) {
            $path = $this->app_path( $user, $domain, $site );
            return $this->run_as( $user, array_merge( [ 'git', '-C', $path ], $args ), $this->user_env( $user, $site, $domain ), $path, $timeout );
        }

        /** Current branch, commit and remote of the checkout, if it is one. */
        private function git_info( $user, $domain, $site ) {
            $path = $this->app_path( $user, $domain, $site );
            if ( ! is_dir( "$path/.git" ) ) return null;
            [ $rc, $out ] = $this->git( $user, $domain, $site, [ 'log', '-1', '--format=%H%x1f%h%x1f%s%x1f%an%x1f%cr' ], 20 );
            [ , $branch ] = $this->git( $user, $domain, $site, [ 'rev-parse', '--abbrev-ref', 'HEAD' ], 20 );
            [ , $remote ] = $this->git( $user, $domain, $site, [ 'remote', 'get-url', 'origin' ], 20 );
            $p = $rc === 0 ? explode( "\x1f", $out ) : [];
            return [
                'branch' => $branch,
                'remote' => $remote,
                'hash'   => $p[0] ?? '',
                'short'  => $p[1] ?? '',
                'subject' => $p[2] ?? '',
                'author' => $p[3] ?? '',
                'when'   => $p[4] ?? '',
            ];
        }

        /* ------------------------------------------------------------------ */
        /* Hestia commands                                                     */
        /* ------------------------------------------------------------------ */

        private function hestia( $bin, ...$args ) {
            $cmd = '/usr/local/hestia/bin/' . $bin;
            foreach ( $args as $a ) $cmd .= ' ' . escapeshellarg( (string) $a );
            exec( $cmd . ' 2>&1', $out, $rc );
            return [ $rc, trim( implode( "\n", $out ) ) ];
        }

        private function hestia_ok( $bin, ...$args ) {
            [ $rc, $out ] = $this->hestia( $bin, ...$args );
            if ( $rc !== 0 ) {
                throw new Exception( ( $out !== '' ? $out : "$bin failed" ) . " (exit $rc)" );
            }
            return $out;
        }

        /* ------------------------------------------------------------------ */
        /* Runtime: web server, PHP, docroot, Node app                         */
        /* ------------------------------------------------------------------ */

        private function program( $user, $id ) {
            return 'hcpp-site-' . $user . '-' . (int) $id;
        }

        private function conf_file( $user, $id ) {
            return self::CONF_DIR . '/' . $this->program( $user, $id ) . '.conf';
        }

        private function app_log_file( $user, $id ) {
            return self::APP_LOG_DIR . "/$user/" . (int) $id . '.log';
        }

        private function supervisorctl( $args ) {
            $cmd = '/usr/bin/supervisorctl';
            foreach ( $args as $a ) $cmd .= ' ' . escapeshellarg( $a );
            exec( $cmd . ' 2>&1', $out, $rc );
            return [ $rc, implode( "\n", $out ) ];
        }

        private function nginx_files( $user, $domain ) {
            $dir = "/home/$user/conf/web/$domain";
            return [ "$dir/nginx.conf_sites", "$dir/nginx.ssl.conf_sites" ];
        }

        private function delete_nginx_files( $user, $domain ) {
            $deleted = false;
            foreach ( $this->nginx_files( $user, $domain ) as $f ) {
                if ( is_file( $f ) || is_link( $f ) ) {
                    unlink( $f );
                    $deleted = true;
                }
            }
            return $deleted;
        }

        private function port( $user, $domain ) {
            global $hcpp;
            return (int) $hcpp->allocate_port( 'sites_port', $user, $domain );
        }

        private function write_nginx_files( $user, $domain ) {
            $port = $this->port( $user, $domain );
            if ( $port < 1 ) throw new Exception( 'Could not allocate a port for the Node app.' );
            $dir = "/home/$user/conf/web/$domain";
            if ( ! is_dir( $dir ) || is_link( $dir ) ) throw new Exception( 'The domain configuration folder is missing.' );
            $loc = "# Managed by the HestiaCP Sites plugin: proxies the site to its Node server.\n"
                 . "location / {\n"
                 . "    proxy_pass http://127.0.0.1:$port;\n"
                 . "    proxy_http_version 1.1;\n"
                 . "    proxy_set_header Upgrade \$http_upgrade;\n"
                 . "    proxy_set_header Connection \$connection_upgrade_sites;\n"
                 . "    proxy_set_header Host \$host;\n"
                 . "    proxy_set_header X-Real-IP \$remote_addr;\n"
                 . "    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;\n"
                 . "    proxy_set_header X-Forwarded-Proto \$scheme;\n"
                 . "    proxy_set_header X-Forwarded-Host \$host;\n"
                 . "    proxy_read_timeout 300s;\n"
                 . "    proxy_buffering off;\n"
                 . "}\n";
            foreach ( $this->nginx_files( $user, $domain ) as $f ) {
                if ( is_link( $f ) ) unlink( $f );
                file_put_contents( $f, $loc );
                chmod( $f, 0644 );
            }
            return $port;
        }

        private function reload_nginx() {
            exec( '/usr/sbin/nginx -t 2>&1', $out, $rc );
            if ( $rc !== 0 ) return implode( "\n", $out );
            exec( '/usr/bin/systemctl reload nginx 2>&1' );
            return '';
        }

        private function write_app_conf( $user, $domain, $site ) {
            $port = $this->port( $user, $domain );
            $log_dir = self::APP_LOG_DIR . "/$user";
            if ( ! is_dir( $log_dir ) ) mkdir( $log_dir, 0750, true );
            $env = $this->user_env( $user, $site );
            $env = [
                'HOME' => $env['HOME'], 'USER' => $user, 'LOGNAME' => $user, 'PATH' => $env['PATH'], 'LANG' => 'C.UTF-8',
                'NODE_ENV' => 'production', 'PORT' => (string) $port, 'HOST' => '127.0.0.1', 'HOSTNAME' => '127.0.0.1',
                'NITRO_PORT' => (string) $port, 'NITRO_HOST' => '127.0.0.1',
            ];
            $env_str = [];
            foreach ( $env as $k => $v ) $env_str[] = $k . '="' . str_replace( '%', '%%', $v ) . '"';
            $command = str_replace( '%', '%%', $site['start_cmd'] );
            $conf  = "; Managed by the HestiaCP Sites plugin ($domain). Changes here are overwritten.\n";
            $conf .= '[program:' . $this->program( $user, $site['id'] ) . "]\n";
            $conf .= "command=/bin/bash -c \"exec $command\"\n";
            $conf .= 'directory=' . $this->app_path( $user, $domain, $site ) . "\n";
            $conf .= "user=$user\n";
            $conf .= 'environment=' . implode( ',', $env_str ) . "\n";
            $conf .= 'autostart=' . ( ! empty( $site['started'] ) ? 'true' : 'false' ) . "\n";
            $conf .= "autorestart=true\nstartsecs=3\nstartretries=5\nstopasgroup=true\nkillasgroup=true\nstopwaitsecs=30\n";
            $conf .= "redirect_stderr=true\n";
            $conf .= 'stdout_logfile=' . $this->app_log_file( $user, $site['id'] ) . "\n";
            $conf .= "stdout_logfile_maxbytes=10MB\nstdout_logfile_backups=3\n";
            $file = $this->conf_file( $user, $site['id'] );
            file_put_contents( "$file.tmp", $conf );
            chmod( "$file.tmp", 0644 );
            rename( "$file.tmp", $file );
            $this->supervisorctl( [ 'reread' ] );
            $this->supervisorctl( [ 'update', $this->program( $user, $site['id'] ) ] );
        }

        private function remove_app( $user, $site ) {
            $program = $this->program( $user, $site['id'] );
            if ( is_file( $this->conf_file( $user, $site['id'] ) ) ) {
                $this->supervisorctl( [ 'stop', $program ] );
                $this->supervisorctl( [ 'remove', $program ] );
                @unlink( $this->conf_file( $user, $site['id'] ) );
                $this->supervisorctl( [ 'reread' ] );
            }
        }

        private function app_status( $user, $site ) {
            if ( ( $site['runtime'] ?? '' ) !== 'node' ) return null;
            [ , $out ] = $this->supervisorctl( [ 'status', $this->program( $user, $site['id'] ) ] );
            if ( preg_match( '/^\S+\s+([A-Z]+)\s*(.*)$/m', trim( $out ), $m ) ) {
                return [ 'state' => $m[1], 'info' => trim( $m[2] ) ];
            }
            return [ 'state' => 'NOT LOADED', 'info' => '' ];
        }

        /** Point the domain's document root at the site's web folder, if that folder exists yet. */
        private function sync_docroot( $user, $domain, $site ) {
            if ( $site['runtime'] === 'node' ) return '';
            $rec = $this->web_record( $user, $domain );
            $current = rtrim( $rec['CUSTOM_DOCROOT'] ?? '', '/' );
            $base = $this->site_path( $user, $domain );
            if ( $this->is_zd( $site ) ) {
                // Hestia stores the resolved path, so the docroot follows each activated release.
                if ( ! is_link( "$base/current" ) ) return 'The domain is switched to zero-downtime releases after the next successful deployment.';
                $rel = 'current' . ( $site['web_dir'] !== '' ? '/' . $site['web_dir'] : '' );
                $target = realpath( "$base/$rel" );
                if ( $target === false || ! is_dir( $target ) ) {
                    return "The web directory {$site['web_dir']} does not exist in the current release.";
                }
                if ( $target !== $current ) $this->hestia_ok( 'v-change-web-domain-docroot', $user, $domain, $domain, $rel );
                return '';
            }
            if ( $site['web_dir'] === '' ) {
                if ( $current !== '' && $current !== $base ) $this->hestia_ok( 'v-change-web-domain-docroot', $user, $domain, 'default' );
                return '';
            }
            $target = realpath( "$base/{$site['web_dir']}" );
            if ( $target === false || ! is_dir( $target ) ) {
                return "The web directory {$site['web_dir']} does not exist yet; it is set after the next successful deployment.";
            }
            if ( $target !== $current ) {
                $this->hestia_ok( 'v-change-web-domain-docroot', $user, $domain, $domain, $site['web_dir'] );
            }
            return '';
        }

        /** PHP version (backend template) for php sites, no-php for static ones. */
        private function sync_backend( $user, $domain, $site ) {
            $rec = $this->web_record( $user, $domain );
            $want = null;
            if ( $site['runtime'] === 'php' ) $want = $site['php'];
            if ( $site['runtime'] === 'static' && is_file( '/usr/local/hestia/data/templates/web/php-fpm/no-php.tpl' ) ) $want = 'no-php';
            if ( $want !== null && $want !== '' && ( $rec['BACKEND'] ?? '' ) !== $want ) {
                $this->hestia_ok( 'v-change-web-domain-backend-tpl', $user, $domain, $want, 'yes' );
            }
        }

        /** Bring Hestia (proxy, backend, docroot) and supervisor in line with the site's runtime. */
        private function apply_runtime( $user, $domain, $site ) {
            $notes = [];
            $rec = $this->web_record( $user, $domain );
            if ( $site['runtime'] === 'node' ) {
                if ( ( $rec['PROXY'] ?? '' ) !== self::PROXY_TPL ) {
                    // Our hook writes the nginx include before Hestia rebuilds and reloads nginx.
                    $this->hestia_ok( 'v-change-web-domain-proxy-tpl', $user, $domain, self::PROXY_TPL );
                }
                $this->write_nginx_files( $user, $domain );
                $err = $this->reload_nginx();
                if ( $err !== '' ) {
                    $this->delete_nginx_files( $user, $domain );
                    $this->hestia( 'v-change-web-domain-proxy-tpl', $user, $domain, 'default' );
                    throw new Exception( "nginx rejected the configuration: $err" );
                }
                $this->write_app_conf( $user, $domain, $site );
            } else {
                $this->remove_app( $user, $site );
                $had_files = $this->delete_nginx_files( $user, $domain );
                if ( ( $rec['PROXY'] ?? '' ) === self::PROXY_TPL ) {
                    $this->hestia_ok( 'v-change-web-domain-proxy-tpl', $user, $domain, 'default' );
                } elseif ( $had_files ) {
                    $this->reload_nginx();
                }
                $this->sync_backend( $user, $domain, $site );
                $n = $this->sync_docroot( $user, $domain, $site );
                if ( $n !== '' ) $notes[] = $n;
            }
            return $notes;
        }

        /** Stop managing: stop the Node app and give the domain back to Hestia's defaults. Files stay. */
        private function teardown( $user, $domain, $site, $domain_going = false ) {
            $this->remove_app( $user, $site );
            $this->delete_nginx_files( $user, $domain );
            @unlink( $this->app_log_file( $user, $site['id'] ) );
            foreach ( glob( $this->app_log_file( $user, $site['id'] ) . '.*' ) ?: [] as $f ) @unlink( $f );
            exec( 'rm -rf ' . escapeshellarg( $this->log_dir( $user, $domain ) ) );
            @unlink( $this->deploy_lock_file( $user, $domain ) );
            global $hcpp;
            $hcpp->delete_port( 'sites_port', $user, $domain );
            if ( ! $domain_going ) {
                $rec = $this->web_record( $user, $domain );
                if ( ( $rec['PROXY'] ?? '' ) === self::PROXY_TPL ) {
                    $this->hestia( 'v-change-web-domain-proxy-tpl', $user, $domain, 'default' );
                } else {
                    $this->reload_nginx();
                }
            }
        }

        /* ------------------------------------------------------------------ */
        /* Actions: sites                                                      */
        /* ------------------------------------------------------------------ */

        private function public_site( $user, $domain, $site, $with_git = false ) {
            $site['domain'] = $domain;
            $site['db_pending'] = ! empty( $site['db_pending'] ) ? [ 'database' => $site['db_pending']['database'], 'username' => $site['db_pending']['username'] ] : null;
            $deploys = $site['deployments'] ?? [];
            $site['last_deploy'] = $deploys ? $this->fix_stale( $user, $domain, end( $deploys ) ) : null;
            $site['app'] = $this->app_status( $user, $site );
            if ( $with_git ) $site['git'] = $this->git_info( $user, $domain, $site );
            return $site;
        }

        /**
         * Is there a site in this domain already? A git checkout, a custom document root, or any files
         * besides Hestia's own placeholder (the "Coming Soon" index.html and robots.txt).
         */
        private function is_set_up( $user, $domain ) {
            $path = $this->site_path( $user, $domain );
            if ( ! is_dir( $path ) || is_link( $path ) ) return false;
            if ( is_dir( "$path/.git" ) ) return true;
            if ( trim( $this->web_record( $user, $domain )['CUSTOM_DOCROOT'] ?? '' ) !== '' ) return true;
            foreach ( array_diff( scandir( $path ) ?: [], [ '.', '..' ] ) as $f ) {
                if ( $f === 'robots.txt' ) continue;
                if ( $f === 'index.html' && is_file( "$path/index.html" ) && ! is_link( "$path/index.html" ) && filesize( "$path/index.html" ) < 8192
                    && strpos( (string) file_get_contents( "$path/index.html" ), '<title>Coming Soon</title>' ) !== false ) continue;
                return true;
            }
            return false;
        }

        /** Work out a set-up site's type, runtime, web folder, PHP version, repository and branch from what is there. */
        private function detect_site( $user, $domain ) {
            $path = $this->site_path( $user, $domain );
            $rec = $this->web_record( $user, $domain );
            $docroot = rtrim( $rec['CUSTOM_DOCROOT'] ?? '', '/' );
            $web_dir = '';
            if ( $docroot !== '' && strpos( $docroot, "$path/" ) === 0 ) {
                try { $web_dir = $this->clean_web_dir( substr( $docroot, strlen( $path ) + 1 ) ); } catch ( Throwable $e ) { $web_dir = ''; }
            }
            $has = function ( $f ) use ( $path ) { return file_exists( "$path/$f" ); };
            $any = function ( $pattern ) use ( $path ) { return (bool) glob( "$path/$pattern" ); };
            $static_backend = ( $rec['BACKEND'] ?? '' ) === 'no-php';
            $node_proxy = ( $rec['PROXY'] ?? '' ) === self::PROXY_TPL;
            if ( $has( 'artisan' ) )                                   { $type = 'laravel';   $runtime = 'php'; }
            elseif ( $has( 'bin/console' ) && $has( 'composer.json' ) ) { $type = 'symfony';   $runtime = 'php'; }
            elseif ( $has( 'wp-config.php' ) || $has( 'wp-load.php' ) ) { $type = 'wordpress'; $runtime = 'php'; }
            elseif ( $any( 'next.config.*' ) )                         { $type = 'nextjs';    $runtime = $node_proxy ? 'node' : 'static'; }
            elseif ( $any( 'nuxt.config.*' ) )                         { $type = 'nuxtjs';    $runtime = $node_proxy ? 'node' : 'static'; }
            elseif ( $has( 'package.json' ) && ( $any( 'vite.config.*' ) || in_array( $web_dir, [ 'dist', 'build' ], true ) ) ) { $type = 'spa'; $runtime = 'static'; }
            elseif ( $has( 'composer.json' ) || $any( '*.php' ) )      { $type = 'php';       $runtime = 'php'; }
            elseif ( $has( 'package.json' ) )                          { $type = $node_proxy ? 'node' : 'other'; $runtime = $node_proxy ? 'node' : ( $static_backend ? 'static' : 'php' ); }
            else                                                       { $type = 'html';      $runtime = 'static'; }
            $php = in_array( $rec['BACKEND'] ?? '', $this->php_templates(), true ) ? $rec['BACKEND'] : 'default';
            $nodes = self::node_versions();
            $site = [
                'type' => $type, 'runtime' => $runtime, 'repo' => '', 'branch' => 'main', 'web_dir' => $web_dir,
                'php' => $php, 'node' => $nodes[0] ?? '', 'start_cmd' => $runtime === 'node' ? ( self::types()[ $type ]['start'] ?? 'npm run start' ) : '',
                'reload_fpm' => true,
            ];
            if ( is_dir( "$path/.git" ) ) {
                $git = $this->git_info( $user, $domain, $site );
                if ( $git['remote'] !== '' ) {
                    try { $site['repo'] = $this->clean_repo( $git['remote'] ); } catch ( Throwable $e ) {}
                }
                if ( $git['branch'] !== '' && $git['branch'] !== 'HEAD' ) {
                    try { $site['branch'] = $this->clean_branch( $git['branch'] ); } catch ( Throwable $e ) {}
                }
            }
            return $site;
        }

        /**
         * Sites that already exist are managed without any setup: only their record is written here,
         * nothing about the domain changes. A site the user stopped managing is not imported again.
         */
        private function import_existing( $user ) {
            $data = $this->load( $user );
            $found = [];
            foreach ( $this->user_domains( $user ) as $domain ) {
                if ( isset( $data['sites'][ $domain ] ) || isset( $data['ignored'][ $domain ] ) ) continue;
                if ( ( $this->web_record( $user, $domain )['SUSPENDED'] ?? 'no' ) === 'yes' ) continue;
                if ( $this->is_set_up( $user, $domain ) ) $found[ $domain ] = $this->detect_site( $user, $domain );
            }
            if ( ! $found ) return;
            $this->with_lock( $user, function () use ( $user, $found ) {
                $data = $this->load( $user );
                foreach ( $found as $domain => $site ) {
                    if ( isset( $data['sites'][ $domain ] ) ) continue;
                    $id = (int) $data['next_id'];
                    $data['next_id'] = $id + 1;
                    $data['sites'][ $domain ] = $site + [
                        'id' => $id, 'script' => self::default_script( $site['type'], $site['runtime'], $site['repo'] !== '' ),
                        'quick_deploy' => false, 'token' => bin2hex( random_bytes( 20 ) ), 'started' => false,
                        'created' => date( 'Y-m-d H:i:s' ), 'imported' => true, 'deployments' => [], 'next_deploy' => 1,
                    ];
                }
                $this->store( $user, $data );
            } );
        }

        private function list_sites( $user ) {
            $this->import_existing( $user );
            $data = $this->load( $user );
            $sites = [];
            $unmanaged = [];
            foreach ( $this->user_domains( $user ) as $domain ) {
                $rec = $this->web_record( $user, $domain );
                $info = [ 'ssl' => ( $rec['SSL'] ?? 'no' ) === 'yes', 'suspended' => ( $rec['SUSPENDED'] ?? 'no' ) === 'yes' ];
                if ( isset( $data['sites'][ $domain ] ) ) {
                    $s = $this->public_site( $user, $domain, $data['sites'][ $domain ] );
                    unset( $s['script'], $s['token'], $s['deployments'] );
                    $sites[] = $s + $info;
                } else {
                    $git = is_dir( $this->site_path( $user, $domain ) . '/.git' );
                    $unmanaged[] = [ 'domain' => $domain, 'git' => $git, 'docroot' => $rec['CUSTOM_DOCROOT'] ?? '' ] + $info;
                }
            }
            return [ 'sites' => $sites, 'unmanaged' => $unmanaged ];
        }

        private function get_site( $user, $domain ) {
            $site = $this->public_site( $user, $domain, $this->get_record( $user, $domain ), true );
            $rec = $this->web_record( $user, $domain );
            $site['hestia'] = [
                'proxy' => $rec['PROXY'] ?? '', 'backend' => $rec['BACKEND'] ?? '', 'docroot' => $rec['CUSTOM_DOCROOT'] ?? '',
                'ssl' => ( $rec['SSL'] ?? 'no' ) === 'yes', 'suspended' => ( $rec['SUSPENDED'] ?? 'no' ) === 'yes',
            ];
            $site['php_templates'] = $this->php_templates();
            $site['node_versions'] = self::node_versions();
            $site['port'] = $site['runtime'] === 'node' ? $this->port( $user, $domain ) : null;
            $deploys = [];
            foreach ( array_reverse( $site['deployments'] ?? [] ) as $d ) $deploys[] = $this->fix_stale( $user, $domain, $d );
            $site['deployments'] = $deploys;
            $site['releases'] = $this->is_zd( $site ) ? $this->releases_info( $user, $domain, $deploys ) : [];
            return $site;
        }

        private function releases_info( $user, $domain, $deploys ) {
            $by = [];
            foreach ( $deploys as $d ) {
                if ( ! empty( $d['release'] ) && $d['status'] === 'success' ) $by[ $d['release'] ] = $d;
            }
            $cur = $this->current_release( $user, $domain );
            $out = [];
            foreach ( $this->list_release_names( $user, $domain ) as $n ) {
                $d = $by[ $n ] ?? null;
                $out[] = [
                    'name' => $n, 'current' => $n === $cur,
                    'date' => preg_replace( '/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)$/', '$1-$2-$3 $4:$5:$6', $n ),
                    'deploy' => $d ? (int) $d['id'] : null, 'commit' => $d['commit'] ?? '', 'message' => $d['message'] ?? '', 'branch' => $d['branch'] ?? '',
                ];
            }
            return $out;
        }

        /** Validate and normalise the editable fields of a site. */
        private function normalise( $in, $existing = null ) {
            $types = self::types();
            $type = (string) ( $in['type'] ?? ( $existing['type'] ?? '' ) );
            if ( ! isset( $types[ $type ] ) ) throw new Exception( 'Choose a site type.' );
            $t = $types[ $type ];
            // Fields left out of $in keep the site's current value (when it still fits the type), else the type default.
            $same_type = $existing && $existing['type'] === $type;
            $runtime = (string) ( $in['runtime'] ?? ( $same_type ? $existing['runtime'] : '' ) );
            if ( ! in_array( $runtime, $t['runtimes'], true ) ) $runtime = $t['runtimes'][0];
            $keep = $same_type && $existing['runtime'] === $runtime;
            if ( array_key_exists( 'web_dir', $in ) ) {
                $web_dir = $this->clean_web_dir( $in['web_dir'] );
            } else {
                $web_dir = $keep ? $existing['web_dir'] : ( $t['web_dir'][ $runtime ] ?? '' );
            }
            $php = (string) ( $in['php'] ?? ( $existing['php'] ?? 'default' ) );
            if ( ! in_array( $php, $this->php_templates(), true ) ) $php = 'default';
            $nodes = self::node_versions();
            $node = (string) ( $in['node'] ?? ( $existing['node'] ?? ( $nodes[0] ?? '' ) ) );
            if ( $node !== '' && ! in_array( $node, $nodes, true ) ) $node = $nodes[0] ?? '';
            $start = '';
            if ( $runtime === 'node' ) {
                $given = (string) ( $in['start_cmd'] ?? '' );
                if ( $given === '' && $keep && ( $existing['start_cmd'] ?? '' ) !== '' ) $given = $existing['start_cmd'];
                $start = $this->clean_start_cmd( $given !== '' ? $given : ( $t['start'] ?? 'npm run start' ) );
            }
            $repo = $this->clean_repo( $in['repo'] ?? ( $existing['repo'] ?? '' ) );
            $zd = array_key_exists( 'zero_downtime', $in ) ? ! empty( $in['zero_downtime'] ) : ! empty( $existing['zero_downtime'] );
            if ( $zd && $repo === '' ) throw new Exception( 'Zero-downtime deployments build each release from the git repository: add one first.' );
            $releases_keep = array_key_exists( 'releases_keep', $in ) ? $in['releases_keep'] : ( $existing['releases_keep'] ?? 1 );
            if ( ! preg_match( '/^\d+$/', (string) $releases_keep ) || (int) $releases_keep < 1 || (int) $releases_keep > self::MAX_RELEASES ) {
                throw new Exception( 'Releases to keep must be a number from 1 to ' . self::MAX_RELEASES . '.' );
            }
            if ( array_key_exists( 'shared_paths', $in ) ) {
                $shared = $this->clean_shared( $in['shared_paths'] );
            } else {
                $shared = $same_type && isset( $existing['shared_paths'] ) ? $existing['shared_paths'] : self::default_shared( $type );
            }
            return [
                'type'       => $type,
                'runtime'    => $runtime,
                'repo'       => $repo,
                'branch'     => $this->clean_branch( $in['branch'] ?? ( $existing['branch'] ?? 'main' ) ),
                'web_dir'    => $web_dir,
                'php'        => $php,
                'node'       => $node,
                'start_cmd'  => $start,
                'reload_fpm' => array_key_exists( 'reload_fpm', $in ) ? ! empty( $in['reload_fpm'] ) : ( $existing['reload_fpm'] ?? true ),
                'zero_downtime' => $zd,
                'releases_keep' => (int) $releases_keep,
                'shared_paths'  => $shared,
            ];
        }

        private function create_site( $user, $in ) {
            if ( $this->user_suspended( $user ) ) throw new Exception( 'This user is suspended.' );
            $domain = strtolower( trim( (string) ( $in['domain'] ?? '' ) ) );
            $domain = preg_replace( '#^https?://#', '', rtrim( $domain, '/' ) );
            if ( ! $this->valid_domain( $domain ) ) throw new Exception( 'Enter a valid domain name, such as example.com or app.example.com.' );
            $fields = $this->normalise( $in );
            if ( $fields['repo'] !== '' || ! empty( $in['deploy'] ) ) $this->assert_shell( $user );
            $dbin = $this->clean_db( $user, $in['db'] ?? null );
            $notes = [];

            // 1. The Hestia web domain, on the IP chosen (one of the user's IPs, as in Hestia's Add Web Domain).
            $created_domain = false;
            if ( ! in_array( $domain, $this->user_domains( $user ), true ) ) {
                $ip = trim( (string) ( $in['ip'] ?? '' ) );
                if ( $ip !== '' ) {
                    $ips = json_decode( $this->hestia_ok( 'v-list-user-ips', $user, 'json' ), true );
                    if ( ! is_array( $ips ) || ! isset( $ips[ $ip ] ) ) throw new Exception( 'Choose one of your IP addresses.' );
                }
                $this->hestia_ok( 'v-add-web-domain', $user, $domain, $ip, 'yes' );
                $created_domain = true;
            }

            $data = $this->with_lock( $user, function () use ( $user, $domain, $fields, $in ) {
                $data = $this->load( $user );
                if ( isset( $data['sites'][ $domain ] ) ) throw new Exception( "$domain is already a managed site." );
                unset( $data['ignored'][ $domain ] );
                $id = (int) $data['next_id'];
                $data['next_id'] = $id + 1;
                $script = trim( (string) ( $in['script'] ?? '' ) ) !== ''
                    ? $this->clean_script( $in['script'] )
                    : self::default_script( $fields['type'], $fields['runtime'], $fields['repo'] !== '' );
                $data['sites'][ $domain ] = $fields + [
                    'id'          => $id,
                    'script'      => $script,
                    'quick_deploy' => false,
                    'token'       => bin2hex( random_bytes( 20 ) ),
                    'started'     => false,
                    'created'     => date( 'Y-m-d H:i:s' ),
                    'deployments' => [],
                    'next_deploy' => 1,
                    'env_prepare' => ! empty( $in['prepare_env'] ),
                ];
                $this->store( $user, $data );
                return $data;
            } );
            $site = $data['sites'][ $domain ];

            // 2. An existing checkout: adopt its remote and branch when none were given.
            $path = $this->site_path( $user, $domain );
            if ( is_dir( "$path/.git" ) ) {
                $git = $this->git_info( $user, $domain, $site );
                $this->update_record( $user, $domain, function ( &$s ) use ( $git, $in ) {
                    if ( $s['repo'] === '' && $git['remote'] !== '' ) {
                        try { $s['repo'] = $this->clean_repo( $git['remote'] ); } catch ( Throwable $e ) {}
                    }
                    if ( trim( (string) ( $in['branch'] ?? '' ) ) === '' && $git['branch'] !== '' && $git['branch'] !== 'HEAD' ) {
                        $s['branch'] = $git['branch'];
                    }
                    if ( trim( (string) ( $in['script'] ?? '' ) ) === '' ) {
                        $s['script'] = self::default_script( $s['type'], $s['runtime'], $s['repo'] !== '' );
                    }
                    if ( $s['repo'] !== '' && $git['remote'] !== $s['repo'] ) {
                        $s['_set_remote'] = true;
                    }
                } );
                $site = $this->get_record( $user, $domain );
                if ( ! empty( $site['_set_remote'] ) ) {
                    $this->git( $user, $domain, $site, [ 'remote', 'set-url', 'origin', $site['repo'] ] );
                    $this->update_record( $user, $domain, function ( &$s ) { unset( $s['_set_remote'] ); } );
                }
            }

            // 3. Web server, PHP version, Node app.
            try {
                $notes = array_merge( $notes, $this->apply_runtime( $user, $domain, $site ) );
            } catch ( Throwable $e ) {
                $notes[] = 'Web server settings: ' . $e->getMessage();
            }

            // 4. Database, and its connection settings for the first deployment.
            $db = null;
            if ( $dbin ) {
                [ $rc, $out ] = $this->hestia( 'v-add-database', $user, $dbin['name'], $dbin['user'], $dbin['password'], $dbin['type'] );
                if ( $rc === 0 ) {
                    $db = $this->db_settings( $user, $dbin );
                    if ( $dbin['write'] ) {
                        $this->update_record( $user, $domain, function ( &$s ) use ( $db ) { $s['db_pending'] = $db; } );
                        $db['target'] = self::db_target( $fields['type'] );
                    }
                } else {
                    $notes[] = "Database not created: $out";
                }
            }

            // 5. SSL.
            if ( ! empty( $in['ssl'] ) ) {
                [ $rc, $out ] = $this->hestia( 'v-add-letsencrypt-domain', $user, $domain );
                if ( $rc !== 0 ) $notes[] = "Let's Encrypt failed (check that $domain points to this server): $out";
            }

            // 6. First deployment.
            $deploy = null;
            $site = $this->get_record( $user, $domain );
            if ( ! empty( $in['deploy'] ) ) {
                $deploy = $this->queue_deploy( $user, $domain, $created_domain ? 'install' : 'manual' );
            }
            return [ 'domain' => $domain, 'created_domain' => $created_domain, 'db' => $db, 'notes' => $notes, 'deploy' => $deploy ];
        }

        private function update_site( $user, $domain, $in ) {
            if ( $this->user_suspended( $user ) ) throw new Exception( 'This user is suspended.' );
            $old = $this->get_record( $user, $domain );
            $fields = $this->normalise( $in, $old );
            $script = array_key_exists( 'script', $in ) ? $this->clean_script( $in['script'] ) : $old['script'];
            $notes = [];
            // A script still at its default follows the site's settings (type, runtime, zero-downtime).
            $old_default = self::default_script( $old['type'], $old['runtime'], $old['repo'] !== '', $this->is_zd( $old ) );
            $new_default = self::default_script( $fields['type'], $fields['runtime'], $fields['repo'] !== '', $fields['zero_downtime'] );
            if ( ! empty( $in['reset_script'] ) || ( ! array_key_exists( 'script', $in ) && $old['script'] === $old_default ) ) {
                $script = $new_default;
            } elseif ( $fields['zero_downtime'] && ! $this->is_zd( $old ) && preg_match( '/^\s*git\s+(fetch|pull|reset|checkout)/m', $script ) ) {
                $notes[] = 'Your deploy script runs git fetch/pull/reset: with zero-downtime releases the code is already checked out in the new release ($SITE_PATH), so remove those lines (or reset the script to the default).';
            }
            if ( $fields['zero_downtime'] && ! $this->is_zd( $old ) ) {
                $notes[] = 'Zero-downtime is on. The next deployment builds a release in public_html/releases and switches the site to it only when the deploy script succeeds. Shared between releases: ' . ( $fields['shared_paths'] ? implode( ', ', $fields['shared_paths'] ) : 'nothing' ) . '.';
            } elseif ( ! $fields['zero_downtime'] && $this->is_zd( $old ) && is_link( $this->site_path( $user, $domain ) . '/current' ) ) {
                $notes[] = 'Zero-downtime is off. The site keeps serving its current release; to deploy in place again, public_html must first be emptied (move releases/, shared/ and current out of it).';
            }
            if ( $script !== $old['script'] ) $this->assert_shell( $user );
            $site = $this->update_record( $user, $domain, function ( &$s ) use ( $fields, $script, $in ) {
                $runtime_changed = $s['runtime'] !== $fields['runtime'];
                $s = array_merge( $s, $fields );
                $s['script'] = $script;
                if ( array_key_exists( 'quick_deploy', $in ) ) $s['quick_deploy'] = ! empty( $in['quick_deploy'] );
                if ( $runtime_changed ) $s['started'] = false;
                return $s;
            } );
            if ( ! $this->is_zd( $site ) && $site['repo'] !== '' && $site['repo'] !== $old['repo'] && is_dir( $this->site_path( $user, $domain ) . '/.git' ) ) {
                [ $rc ] = $this->git( $user, $domain, $site, [ 'remote', 'set-url', 'origin', $site['repo'] ] );
                if ( $rc !== 0 ) $this->git( $user, $domain, $site, [ 'remote', 'add', 'origin', $site['repo'] ] );
            }
            $notes = array_merge( $notes, $this->apply_runtime( $user, $domain, $site ) );
            if ( $site['runtime'] === 'node' && ! empty( $site['started'] )
                && ( $site['start_cmd'] !== $old['start_cmd'] || $site['node'] !== $old['node'] ) ) {
                $this->supervisorctl( [ 'restart', $this->program( $user, $site['id'] ) ] );
            }
            return [ 'notes' => $notes ];
        }

        /** Save (or reset) the deploy script; optionally queue a deployment with it right away. */
        private function save_script( $user, $domain, $in ) {
            if ( $this->user_suspended( $user ) ) throw new Exception( 'This user is suspended.' );
            $this->assert_shell( $user );
            $site = $this->update_record( $user, $domain, function ( &$s ) use ( $in ) {
                $s['script'] = ! empty( $in['reset'] )
                    ? self::default_script( $s['type'], $s['runtime'], $s['repo'] !== '', $this->is_zd( $s ) )
                    : $this->clean_script( $in['script'] ?? '' );
                $s['script_updated'] = date( 'Y-m-d H:i:s' );
                return $s;
            } );
            $deploy = ! empty( $in['deploy'] ) ? $this->queue_deploy( $user, $domain, 'manual' ) : null;
            return [ 'deploy' => $deploy ];
        }

        private function remove_site( $user, $domain ) {
            return $this->with_lock( $user, function () use ( $user, $domain ) {
                $data = $this->load( $user );
                if ( ! isset( $data['sites'][ $domain ] ) ) throw new Exception( 'That site is not managed by Sites.' );
                $this->teardown( $user, $domain, $data['sites'][ $domain ] );
                unset( $data['sites'][ $domain ] );
                $data['ignored'][ $domain ] = true;
                $this->store( $user, $data );
                return true;
            } );
        }

        private function rebuild( $user ) {
            $errors = [];
            foreach ( $this->load( $user )['sites'] as $domain => $site ) {
                if ( ! in_array( $domain, $this->user_domains( $user ), true ) ) continue;
                try {
                    $this->apply_runtime( $user, $domain, $site );
                } catch ( Throwable $e ) {
                    $errors[] = "$domain: " . $e->getMessage();
                }
            }
            return [ 'errors' => $errors ];
        }

        /* ------------------------------------------------------------------ */
        /* Actions: branches                                                   */
        /* ------------------------------------------------------------------ */

        private function remote_branches( $user, $domain ) {
            $site = $this->get_record( $user, $domain );
            if ( $site['repo'] === '' ) throw new Exception( 'This site has no repository.' );
            $this->assert_shell( $user );
            $env = $this->user_env( $user, $site, $domain );
            [ $rc, $out ] = $this->run_as( $user, [ 'git', 'ls-remote', '--heads', '--', $site['repo'] ], $env, null, 45 );
            if ( $rc !== 0 ) {
                throw new Exception( 'Could not list the branches. If the repository is private, add your deploy key to it. ' . $this->tail( $out, 500 ) );
            }
            $branches = [];
            foreach ( explode( "\n", $out ) as $line ) {
                if ( preg_match( '#\trefs/heads/(.+)$#', trim( $line ), $m ) ) $branches[] = $m[1];
            }
            sort( $branches, SORT_NATURAL | SORT_FLAG_CASE );
            return $branches;
        }

        private function switch_branch( $user, $domain, $branch, $deploy ) {
            $branch = $this->clean_branch( $branch );
            $this->update_record( $user, $domain, function ( &$s ) use ( $branch ) {
                if ( $s['repo'] === '' ) throw new Exception( 'This site has no repository.' );
                $s['branch'] = $branch;
            } );
            // The runner checks out $SITE_BRANCH before running the deploy script, so a deployment does the switch.
            return $deploy ? $this->queue_deploy( $user, $domain, 'branch switch' ) : null;
        }

        /* ------------------------------------------------------------------ */
        /* Actions: deployments                                                */
        /* ------------------------------------------------------------------ */

        private function deploy_running( $user, $domain ) {
            $fh = fopen( $this->deploy_lock_file( $user, $domain ), 'c' );
            $free = flock( $fh, LOCK_EX | LOCK_NB );
            if ( $free ) flock( $fh, LOCK_UN );
            fclose( $fh );
            return ! $free;
        }

        /** A deployment left "running" or "queued" with no runner holding the lock has died. */
        private function fix_stale( $user, $domain, $d ) {
            if ( in_array( $d['status'], [ 'running', 'queued' ], true ) && ! $this->deploy_running( $user, $domain ) ) {
                $age = time() - strtotime( $d['queued'] ?? 'now' );
                if ( $d['status'] === 'running' || $age > 60 ) $d['status'] = 'failed';
            }
            return $d;
        }

        /**
         * Queue a deployment. If one is running, the new one waits for it (its runner blocks on the
         * site's deploy lock); if one is already waiting, that one is returned instead, since it
         * fetches the branch when it starts and so deploys the latest push anyway.
         * Returns [id, existing (bool), behind (bool: waits for a running deployment)].
         */
        private function queue_deploy( $user, $domain, $trigger ) {
            if ( $this->user_suspended( $user ) ) throw new Exception( 'This user is suspended.' );
            $this->assert_shell( $user );
            $rec = $this->web_record( $user, $domain );
            if ( ( $rec['SUSPENDED'] ?? 'no' ) === 'yes' ) throw new Exception( 'This domain is suspended.' );
            $running = $this->deploy_running( $user, $domain );
            $res = $this->update_record( $user, $domain, function ( &$s ) use ( $trigger, $running ) {
                foreach ( $s['deployments'] as &$d ) {
                    if ( $d['status'] !== 'queued' ) continue;
                    if ( $running || time() - strtotime( $d['queued'] ) < 60 ) {
                        return [ 'id' => (int) $d['id'], 'existing' => true ];
                    }
                    // Its runner never started.
                    $d['status'] = 'failed';
                    $d['finished'] = date( 'Y-m-d H:i:s' );
                    $d['message'] = 'The deployment never started.';
                }
                unset( $d );
                $id = (int) $s['next_deploy'];
                $s['next_deploy'] = $id + 1;
                $s['deployments'][] = [
                    'id' => $id, 'trigger' => $trigger, 'branch' => $s['branch'], 'status' => 'queued',
                    'queued' => date( 'Y-m-d H:i:s' ), 'started' => null, 'finished' => null, 'commit' => '', 'message' => '',
                ];
                return [ 'id' => $id, 'existing' => false ];
            } );
            if ( ! $res['existing'] ) {
                $cmd = '/usr/bin/nohup /usr/bin/setsid /usr/local/hestia/bin/v-invoke-plugin sites_run_job '
                    . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . ' ' . (int) $res['id'] . ' > /dev/null 2>&1 &';
                exec( $cmd );
            }
            return $res + [ 'behind' => $running ];
        }

        private function set_deploy( $user, $domain, $id, array $changes ) {
            $this->update_record( $user, $domain, function ( &$s ) use ( $id, $changes ) {
                foreach ( $s['deployments'] as &$d ) {
                    if ( (int) $d['id'] === $id ) $d = array_merge( $d, $changes );
                }
            } );
        }

        /** The bash that runs before the user's deploy script: clone, or check out the site's branch. */
        private function prelude( $site ) {
            if ( $this->is_zd( $site ) ) return $this->zd_prelude( $site );
            $p = "set -e\nset -o pipefail\ncd \"\$SITE_PATH\"\n";
            $p .= "echo \"Deploying \$SITE_DOMAIN (\$SITE_TYPE) as \$USER at \$(date '+%Y-%m-%d %H:%M:%S %Z')\"\n";
            if ( $site['repo'] === '' ) {
                return $p . $this->env_prelude( $site );
            }
            $p .= <<<'BASH'
if [ ! -d .git ]; then
    if [ -e .hcpp-releases ] && [ -L current ]; then
        echo "ERROR: public_html holds zero-downtime releases (releases/, shared/, current)."
        echo "Turn zero-downtime back on in Settings, or move those out of public_html to deploy in place."
        exit 1
    fi
    shopt -s dotglob nullglob
    for f in *; do
        case "$f" in
            index.html|robots.txt) ;;
            *) echo "ERROR: $SITE_PATH is not empty ($f) and is not a git checkout."
               echo "Empty the folder (File Manager or SSH), then deploy again to clone the repository."
               exit 1 ;;
        esac
    done
    rm -f index.html robots.txt
    shopt -u dotglob nullglob
    echo "==> Cloning $SITE_REPO ($SITE_BRANCH)"
    git clone --branch "$SITE_BRANCH" -- "$SITE_REPO" .
else
    if [ "$(git remote get-url origin 2>/dev/null)" != "$SITE_REPO" ]; then
        git remote set-url origin "$SITE_REPO" 2>/dev/null || git remote add origin "$SITE_REPO"
    fi
    echo "==> Fetching $SITE_BRANCH"
    git fetch origin "$SITE_BRANCH"
    if [ "$(git rev-parse --abbrev-ref HEAD)" != "$SITE_BRANCH" ]; then
        echo "==> Switching to branch $SITE_BRANCH"
        git checkout -f -B "$SITE_BRANCH" "origin/$SITE_BRANCH"
    fi
fi

BASH;
            $p .= $this->env_prelude( $site );
            $p .= "echo \"==> Running deploy script\"\n\n";
            return $p;
        }

        /**
         * Bash shared by the zero-downtime steps. hcpp_link_shared <release>: each shared path is a
         * link into $SITE_SHARED; what the release has and shared/ does not yet (a first .env, the
         * repository's storage/ skeleton) is moved into shared/ first.
         */
        private function zd_functions() {
            return <<<'BASH'
hcpp_link_shared() {
    local rel="$1" p r s
    for p in $SITE_SHARED_PATHS; do
        r="$rel/$p"; s="$SITE_SHARED/$p"
        if [ -L "$r" ]; then
            [ "$(readlink "$r")" = "$s" ] && continue
            rm -f "$r"
        fi
        if [ ! -e "$s" ] && [ -e "$r" ]; then
            mkdir -p "$(dirname "$s")"
            mv "$r" "$s"
            echo "    shared: $p (taken from this release)"
        fi
        [ -e "$s" ] || continue
        rm -rf "$r"
        mkdir -p "$(dirname "$r")"
        ln -s "$s" "$r"
    done
    return 0
}

BASH;
        }

        /** Zero-downtime prelude: update the repository cache, then build a fresh release from it. */
        private function zd_prelude( $site ) {
            $p = "set -e\nset -o pipefail\n" . $this->zd_functions();
            $p .= <<<'BASH'
cd "$SITE_BASE"
echo "Deploying $SITE_DOMAIN ($SITE_TYPE) as $USER at $(date '+%Y-%m-%d %H:%M:%S %Z'): release $SITE_RELEASE_NAME"
if [ ! -e .hcpp-releases ]; then
    if [ -d .git ]; then
        for n in releases shared current .repo.git; do
            if [ -e "$n" ] || [ -L "$n" ]; then
                echo "ERROR: public_html/$n already exists in this site, so it cannot hold zero-downtime releases."
                exit 1
            fi
        done
    fi
    touch .hcpp-releases
fi
if [ -e current ] && [ ! -L current ]; then
    echo "ERROR: public_html/current exists and is not a link to a release. Move it away and deploy again."
    exit 1
fi
mkdir -p releases "$SITE_SHARED"

if [ ! -d .repo.git ]; then
    echo "==> Cloning $SITE_REPO (repository cache)"
    git clone --bare --quiet -- "$SITE_REPO" .repo.git
else
    git -C .repo.git remote set-url origin "$SITE_REPO"
fi
echo "==> Fetching $SITE_BRANCH"
git -C .repo.git fetch --quiet --prune origin "+refs/heads/$SITE_BRANCH:refs/heads/$SITE_BRANCH"

echo "==> Creating release $SITE_RELEASE_NAME"
git clone --quiet --branch "$SITE_BRANCH" -- "$SITE_BASE/.repo.git" "$SITE_RELEASE"
cd "$SITE_RELEASE"
git remote set-url origin "$SITE_REPO"
if [ -f .gitmodules ]; then
    echo "==> Submodules"
    git submodule update --init --recursive
fi
echo "    $(git log -1 --format='%h %s (%an)')"

if [ -d "$SITE_BASE/.git" ]; then
    # First release of a site deployed in place so far: copy its shared files (the live site keeps them).
    for p in $SITE_SHARED_PATHS; do
        if [ ! -e "$SITE_SHARED/$p" ] && [ -e "$SITE_BASE/$p" ] && [ ! -L "$SITE_BASE/$p" ]; then
            mkdir -p "$(dirname "$SITE_SHARED/$p")"
            cp -a "$SITE_BASE/$p" "$SITE_SHARED/$p"
            echo "    shared: $p (copied from the in-place site)"
        fi
    done
fi
[ -n "$SITE_SHARED_PATHS" ] && echo "==> Linking shared files: $SITE_SHARED_PATHS"
hcpp_link_shared "$SITE_RELEASE"

BASH;
            $p .= $this->env_prelude( $site );
            $p .= "echo \"==> Running deploy script\"\n\n";
            return $p;
        }

        /** Bash run after a successful deploy script: link new shared files, then switch current atomically. */
        private function zd_activate_script() {
            return "set -e\n" . $this->zd_functions() . <<<'BASH'
cd "$SITE_BASE"
[ -d "releases/$SITE_RELEASE_NAME" ] || { echo "ERROR: release $SITE_RELEASE_NAME is missing"; exit 1; }
hcpp_link_shared "$SITE_BASE/releases/$SITE_RELEASE_NAME"
ln -sfn "releases/$SITE_RELEASE_NAME" .current.hcpp-tmp
mv -Tf .current.hcpp-tmp current
echo "==> Activated release $SITE_RELEASE_NAME"
BASH;
        }

        /** Bash that moves a former in-place site's files out of public_html, into private/. */
        private function zd_legacy_script() {
            return <<<'BASH'
set -e
cd "$SITE_BASE"
[ -d .git ] || exit 0
dest="$SITE_PRIVATE/sites-inplace-$(date +%Y%m%d%H%M%S)"
mkdir -p "$dest"
shopt -s dotglob nullglob
for f in *; do
    case "$f" in
        releases|shared|current|.repo.git|.hcpp-releases) ;;
        *) mv -- "$f" "$dest/" ;;
    esac
done
echo "==> The previous in-place files were moved out of public_html to ${dest#$HOME/}"
BASH;
        }

        /** Environment for the zero-downtime steps of one release. */
        private function zd_env( $user, $domain, $site, $name ) {
            $base = $this->site_path( $user, $domain );
            return [
                'SITE_BASE' => $base,
                'SITE_SHARED' => "$base/shared",
                'SITE_CURRENT' => "$base/current",
                'SITE_RELEASE' => "$base/releases/$name",
                'SITE_RELEASE_NAME' => $name,
                'SITE_PATH' => "$base/releases/$name",
                'SITE_PRIVATE' => "/home/$user/web/$domain/private",
                'SITE_SHARED_PATHS' => implode( ' ', $site['shared_paths'] ?? [] ),
            ];
        }

        /** Run a bash script (given on stdin) as the user; returns [exit code, output]. */
        private function run_bash( $user, $env, $script, $timeout = 120 ) {
            return $this->run_as( $user, [ '/bin/bash', '-s' ], $env, $env['SITE_BASE'] ?? null, $timeout, $script );
        }

        /** Delete a release folder, as the user. Never the active one. */
        private function delete_release( $user, $domain, $name ) {
            if ( ! preg_match( self::RELEASE_RE, $name ) || $name === $this->current_release( $user, $domain ) ) return false;
            $dir = $this->site_path( $user, $domain ) . "/releases/$name";
            if ( ! is_dir( $dir ) || is_link( $dir ) ) return false;
            [ $rc ] = $this->run_as( $user, [ 'rm', '-rf', '--', $dir ], $this->user_env( $user ), $this->site_path( $user, $domain ), 600 );
            return $rc === 0;
        }

        /** Keep the newest N releases (and always the active one). Returns the names deleted. */
        private function prune_releases( $user, $domain, $site ) {
            $keep = max( 1, min( self::MAX_RELEASES, (int) ( $site['releases_keep'] ?? 1 ) ) );
            $cur = $this->current_release( $user, $domain );
            $deleted = [];
            $n = 0;
            foreach ( $this->list_release_names( $user, $domain ) as $name ) {
                if ( $name === $cur || $n < $keep ) {
                    $n++;
                    continue;
                }
                if ( $this->delete_release( $user, $domain, $name ) ) $deleted[] = $name;
            }
            return $deleted;
        }

        /** Rollback: point current (and the docroot / Node app) at an older release. */
        private function activate_release( $user, $domain, $name ) {
            if ( $this->user_suspended( $user ) ) throw new Exception( 'This user is suspended.' );
            $this->assert_shell( $user );
            $site = $this->get_record( $user, $domain );
            if ( ! $this->is_zd( $site ) ) throw new Exception( 'This site does not use zero-downtime releases.' );
            if ( ! preg_match( self::RELEASE_RE, $name ) || ! in_array( $name, $this->list_release_names( $user, $domain ), true ) ) {
                throw new Exception( 'That release no longer exists.' );
            }
            $lock = fopen( $this->deploy_lock_file( $user, $domain ), 'c' );
            if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
                fclose( $lock );
                throw new Exception( 'A deployment is running: wait for it to finish.' );
            }
            try {
                $env = $this->user_env( $user, $site, $domain );
                $env = array_merge( $env, $this->zd_env( $user, $domain, $site, $name ) );
                [ $rc, $out ] = $this->run_bash( $user, $env, $this->zd_activate_script() );
                if ( $rc !== 0 ) throw new Exception( 'Could not activate the release: ' . $this->tail( $out, 500 ) );
                $notes = $this->after_deploy( $user, $domain );
                $this->update_record( $user, $domain, function ( &$s ) use ( $name ) { $s['activated'] = [ 'release' => $name, 'at' => date( 'Y-m-d H:i:s' ) ]; } );
                return [ 'notes' => $notes ];
            } finally {
                flock( $lock, LOCK_UN );
                fclose( $lock );
            }
        }

        /**
         * Bash that prepares the app's environment file on the first deployment(s) after the site was created:
         *  - env_prepare: creates .env from .env.example (Symfony: .env.local) with production values. Only a file
         *    created here is filled in, so an existing .env is never changed.
         *  - db_pending: writes the new database's connection settings (values come from SITE_DB_*).
         * Both are cleared after the first successful deployment.
         */
        private function env_prelude( $site ) {
            $prepare = ! empty( $site['env_prepare'] );
            $db = ! empty( $site['db_pending'] );
            if ( ! $prepare && ! $db ) return '';
            $p = <<<'BASH'
hcpp_set_env() {
    # Set KEY=VALUE in an env file, replacing an existing (or commented-out) KEY line.
    local f="$1"
    touch "$f"
    if grep -qE "^#? *$2=" "$f"; then
        K="$2" V="$3" awk 'BEGIN { done = 0 } { if (!done && $0 ~ "^#? *" ENVIRON["K"] "=") { print ENVIRON["K"] "=" ENVIRON["V"]; done = 1 } else print }' "$f" > "$f.hcpp-tmp" && cat "$f.hcpp-tmp" > "$f" && rm -f "$f.hcpp-tmp"
    else
        [ -s "$f" ] && [ -n "$(tail -c1 "$f")" ] && echo >> "$f"
        echo "$2=$3" >> "$f"
    fi
}
hcpp_new_env=0
echo "==> Preparing the environment"

BASH;
            switch ( $site['type'] ) {
                case 'laravel':
                case 'php':
                    if ( $prepare ) {
                        $p .= <<<'BASH'
if [ ! -f .env ]; then
    if [ -f .env.example ]; then cp .env.example .env; else touch .env; fi
    hcpp_new_env=1
    echo "    .env created$( [ -f .env.example ] && echo ' from .env.example')"
fi

BASH;
                        if ( $site['type'] === 'laravel' ) {
                            $p .= <<<'BASH'
if [ "$hcpp_new_env" = 1 ]; then
    hcpp_set_env .env APP_ENV production
    hcpp_set_env .env APP_DEBUG false
    hcpp_set_env .env APP_URL "$SITE_URL"
    echo "    APP_ENV=production APP_DEBUG=false APP_URL=$SITE_URL (APP_KEY is generated by the deploy script)"
fi

BASH;
                        }
                    }
                    if ( $db ) {
                        $p .= <<<'BASH'
if [ ! -f .env ] && [ -f .env.example ]; then cp .env.example .env; fi
hcpp_set_env .env DB_CONNECTION "$SITE_DB_TYPE"
hcpp_set_env .env DB_HOST "$SITE_DB_HOST"
hcpp_set_env .env DB_PORT "$SITE_DB_PORT"
hcpp_set_env .env DB_DATABASE "$SITE_DB_DATABASE"
hcpp_set_env .env DB_USERNAME "$SITE_DB_USERNAME"
hcpp_set_env .env DB_PASSWORD "$SITE_DB_PASSWORD"
echo "    DB_CONNECTION=$SITE_DB_TYPE DB_DATABASE=$SITE_DB_DATABASE DB_USERNAME=$SITE_DB_USERNAME"

BASH;
                    }
                    $p .= "[ -f .env ] && chmod 640 .env\n\n";
                    break;
                case 'symfony':
                    if ( $prepare ) {
                        $p .= <<<'BASH'
if [ ! -f .env.local ]; then
    hcpp_set_env .env.local APP_ENV prod
    hcpp_set_env .env.local APP_DEBUG 0
    hcpp_set_env .env.local APP_SECRET "$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    echo "    .env.local created: APP_ENV=prod, new APP_SECRET"
fi

BASH;
                    }
                    if ( $db ) {
                        $p .= <<<'BASH'
hcpp_set_env .env.local DATABASE_URL "\"$SITE_DB_URL\""
echo "    .env.local: DATABASE_URL for $SITE_DB_DATABASE"

BASH;
                    }
                    $p .= "[ -f .env.local ] && chmod 640 .env.local\n\n";
                    break;
                case 'wordpress':
                    if ( $db ) {
                        $p .= <<<'BASH'
if [ ! -f wp-config.php ] && [ -f wp-config-sample.php ]; then
    /usr/bin/php -r '
        $c = file_get_contents("wp-config-sample.php");
        $c = str_replace(["database_name_here", "username_here", "password_here"], [getenv("SITE_DB_DATABASE"), getenv("SITE_DB_USERNAME"), getenv("SITE_DB_PASSWORD")], $c);
        $c = str_replace("\x27localhost\x27", "\x27" . getenv("SITE_DB_HOST") . "\x27", $c);
        $c = preg_replace_callback("/put your unique phrase here/", function () { return bin2hex(random_bytes(32)); }, $c);
        file_put_contents("wp-config.php", $c);
    '
    chmod 640 wp-config.php
    echo "    wp-config.php created for $SITE_DB_DATABASE, with fresh salts"
else
    echo "    wp-config.php already exists (or there is no wp-config-sample.php): left as it is"
fi

BASH;
                    }
                    break;
                default:
                    if ( $prepare ) {
                        $p .= <<<'BASH'
if [ ! -f .env ] && [ -f .env.example ]; then
    cp .env.example .env
    echo "    .env created from .env.example: review it under Environment"
fi

BASH;
                    }
                    if ( $db ) {
                        $p .= <<<'BASH'
hcpp_set_env .env DATABASE_URL "\"$SITE_DB_URL\""
echo "    .env: DATABASE_URL for $SITE_DB_DATABASE"

BASH;
                    }
                    $p .= "[ -f .env ] && chmod 640 .env\n\n";
            }
            return $p;
        }

        private function run_job( $user, $domain, $id ) {
            // Wait for a running deployment of this site to finish (queued behind it), then take its lock.
            $lock = fopen( $this->deploy_lock_file( $user, $domain ), 'c' );
            $deadline = time() + self::DEPLOY_TIMEOUT + 300;
            while ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
                if ( time() > $deadline ) {
                    $this->set_deploy( $user, $domain, $id, [ 'status' => 'failed', 'finished' => date( 'Y-m-d H:i:s' ), 'message' => 'Gave up waiting for the previous deployment.' ] );
                    fclose( $lock );
                    return false;
                }
                usleep( 500000 );
            }
            $release = null;
            try {
                $site = $this->get_record( $user, $domain );
                $found = false;
                foreach ( $site['deployments'] as $d ) {
                    if ( (int) $d['id'] === $id && $d['status'] === 'queued' ) $found = true;
                }
                if ( ! $found ) throw new Exception( 'That deployment is not queued.' );
                $zd = $this->is_zd( $site ) && $site['repo'] !== '';
                $start = [ 'status' => 'running', 'started' => date( 'Y-m-d H:i:s' ), 'branch' => $site['branch'] ];
                if ( $zd ) {
                    $existing = $this->list_release_names( $user, $domain );
                    do {
                        $release = date( 'YmdHis' );
                        if ( in_array( $release, $existing, true ) ) sleep( 1 );
                    } while ( in_array( $release, $existing, true ) );
                    $start['release'] = $release;
                }
                $this->set_deploy( $user, $domain, $id, $start );

                $dir = $this->log_dir( $user, $domain );
                if ( ! is_dir( $dir ) ) mkdir( $dir, 0700, true );
                $log = "$dir/$id.log";
                $script = "$dir/$id.sh";
                file_put_contents( $script, $this->prelude( $site ) . "\n" . $site['script'] );
                chmod( $script, 0600 );
                file_put_contents( $log, '' );

                $path = $this->site_path( $user, $domain );
                $env = $this->user_env( $user, $site, $domain );
                $env['SITE_DEPLOY_ID'] = (string) $id;
                if ( $zd ) $env = array_merge( $env, $this->zd_env( $user, $domain, $site, $release ) );
                $full = [ '/usr/bin/timeout', '-k', '30', (string) self::DEPLOY_TIMEOUT, '/usr/sbin/runuser', '-u', $user, '--', '/usr/bin/env', '-i' ];
                foreach ( $env as $k => $v ) $full[] = "$k=$v";
                $full = array_merge( $full, [ '/bin/bash', '-s' ] );
                $started = time();
                // The script file is opened here, as root, and handed over as stdin: the user never sees the file.
                $proc = proc_open( $full, [ 0 => [ 'file', $script, 'r' ], 1 => [ 'file', $log, 'a' ], 2 => [ 'file', $log, 'a' ] ], $pipes, is_dir( $path ) ? $path : "/home/$user" );
                $rc = is_resource( $proc ) ? proc_close( $proc ) : 1;
                @unlink( $script );

                $post = [];
                if ( $rc === 0 && $zd ) {
                    // Switch to the new release only now that the deploy script succeeded.
                    [ $arc, $aout ] = $this->run_bash( $user, $env, $this->zd_activate_script() );
                    if ( $aout !== '' ) $post[] = $aout;
                    if ( $arc !== 0 ) {
                        $rc = $arc;
                        $post[] = 'The release could not be activated: the site still serves the previous one.';
                    }
                }
                if ( $rc === 0 ) {
                    if ( ! empty( $site['db_pending'] ) || ! empty( $site['env_prepare'] ) ) {
                        $this->update_record( $user, $domain, function ( &$s ) { unset( $s['db_pending'], $s['env_prepare'] ); } );
                    }
                    $post = array_merge( $post, $this->after_deploy( $user, $domain ) );
                    if ( $zd ) {
                        // A site deployed in place until now: its old files leave public_html once the release is live.
                        [ , $lout ] = $this->run_bash( $user, $env, $this->zd_legacy_script(), 300 );
                        if ( $lout !== '' ) $post[] = $lout;
                        $gone = $this->prune_releases( $user, $domain, $this->get_record( $user, $domain ) );
                        if ( $gone ) $post[] = '==> Removed old release' . ( count( $gone ) > 1 ? 's' : '' ) . ': ' . implode( ', ', $gone );
                    }
                } else {
                    if ( $rc === 124 || $rc === 137 ) {
                        $post[] = 'Stopped: the deployment took longer than ' . ( self::DEPLOY_TIMEOUT / 60 ) . ' minutes.';
                    }
                    if ( $zd && $this->delete_release( $user, $domain, $release ) ) {
                        $post[] = "==> Release $release removed; the site still serves " . ( $this->current_release( $user, $domain ) ? 'release ' . $this->current_release( $user, $domain ) : 'its previous files' ) . '.';
                    }
                }
                $tail = "\n" . ( $rc === 0 ? 'Deployment finished' : "Deployment FAILED (exit code $rc)" ) . ' in ' . ( time() - $started ) . "s.\n";
                foreach ( $post as $p ) $tail .= "$p\n";
                file_put_contents( $log, $tail, FILE_APPEND );
                chmod( $log, 0600 );

                $git = $rc === 0 || ! $zd ? $this->git_info( $user, $domain, $this->get_record( $user, $domain ) ) : null;
                $this->set_deploy( $user, $domain, $id, [
                    'status' => $rc === 0 ? 'success' : 'failed',
                    'finished' => date( 'Y-m-d H:i:s' ),
                    'exit' => $rc,
                    'commit' => $git['short'] ?? '',
                    'message' => $git['subject'] ?? '',
                ] );
                $this->prune_deploys( $user, $domain );
                return [ 'exit' => $rc ];
            } catch ( Throwable $e ) {
                $this->set_deploy( $user, $domain, $id, [ 'status' => 'failed', 'finished' => date( 'Y-m-d H:i:s' ), 'message' => $e->getMessage() ] );
                throw $e;
            } finally {
                flock( $lock, LOCK_UN );
                fclose( $lock );
            }
        }

        /** After a successful script: docroot, PHP opcache, (re)start the Node app. Returns notes for the log. */
        private function after_deploy( $user, $domain ) {
            $notes = [];
            $site = $this->get_record( $user, $domain );
            try {
                if ( $site['runtime'] === 'node' ) {
                    $first = empty( $site['started'] );
                    if ( $first ) {
                        $this->update_record( $user, $domain, function ( &$s ) { $s['started'] = true; } );
                        $site['started'] = true;
                    }
                    $this->write_app_conf( $user, $domain, $site );
                    [ , $out ] = $this->supervisorctl( [ 'restart', $this->program( $user, $site['id'] ) ] );
                    $notes[] = '==> Node app ' . ( $first ? 'started' : 'restarted' ) . ': ' . trim( $out );
                } else {
                    $n = $this->sync_docroot( $user, $domain, $site );
                    $notes[] = $n !== '' ? "WARNING: $n" : '==> Document root: public_html' . ( $this->is_zd( $site ) ? '/current' : '' ) . ( $site['web_dir'] !== '' ? '/' . $site['web_dir'] : '' )
                        . ( $this->is_zd( $site ) && $this->current_release( $user, $domain ) ? ' (release ' . $this->current_release( $user, $domain ) . ')' : '' );
                    if ( $site['runtime'] === 'php' && ! empty( $site['reload_fpm'] ) ) {
                        $bin = $this->php_bin( $site['php'] );
                        $ver = preg_match( '/php(\d+\.\d+)$/', $bin, $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
                        if ( $bin === '/usr/bin/php' ) {
                            $ver = trim( (string) shell_exec( '/usr/bin/php -r ' . escapeshellarg( 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' ) ) );
                        }
                        if ( preg_match( '/^\d+\.\d+$/', $ver ) ) {
                            exec( '/usr/bin/systemctl reload ' . escapeshellarg( "php$ver-fpm" ) . ' 2>&1', $o, $rc );
                            $notes[] = $rc === 0 ? "==> Reloaded php$ver-fpm (clears OPcache)" : "WARNING: could not reload php$ver-fpm";
                        }
                    }
                }
            } catch ( Throwable $e ) {
                $notes[] = 'WARNING: ' . $e->getMessage();
            }
            return $notes;
        }

        private function prune_deploys( $user, $domain ) {
            $this->update_record( $user, $domain, function ( &$s ) use ( $user, $domain ) {
                while ( count( $s['deployments'] ) > self::KEEP_DEPLOYS ) {
                    $old = array_shift( $s['deployments'] );
                    @unlink( $this->log_dir( $user, $domain ) . '/' . (int) $old['id'] . '.log' );
                }
            } );
        }

        private function deploy_log( $user, $domain, $id ) {
            $site = $this->get_record( $user, $domain );
            $dep = null;
            foreach ( $site['deployments'] as $d ) {
                if ( (int) $d['id'] === $id ) $dep = $this->fix_stale( $user, $domain, $d );
            }
            if ( ! $dep ) throw new Exception( 'That deployment no longer exists.' );
            $file = $this->log_dir( $user, $domain ) . "/$id.log";
            return [ 'deployment' => $dep, 'log' => is_file( $file ) ? $this->read_tail( $file, 400 * 1024 ) : '' ];
        }

        private function webhook( $user, $domain, $token, $ref ) {
            $site = $this->get_record( $user, $domain );
            if ( empty( $site['quick_deploy'] ) || ! hash_equals( (string) $site['token'], $token ) ) {
                throw new Exception( 'Forbidden.' );
            }
            // GitHub, GitLab and Bitbucket push events carry refs/heads/<branch>; deploy only the site's branch.
            if ( $ref !== '' && $ref !== 'refs/heads/' . $site['branch'] && $ref !== $site['branch'] ) {
                return [ 'skipped' => 'Push to ' . $ref . ' ignored: the site deploys ' . $site['branch'] . '.' ];
            }
            return $this->queue_deploy( $user, $domain, 'webhook' );
        }

        private function regenerate_token( $user, $domain ) {
            return $this->update_record( $user, $domain, function ( &$s ) {
                $s['token'] = bin2hex( random_bytes( 20 ) );
                return true;
            } );
        }

        /* ------------------------------------------------------------------ */
        /* Actions: environment file, Node app, deploy key                     */
        /* ------------------------------------------------------------------ */

        /** .env is read and written as the user, so symlinks can never reach files the user cannot. */
        /** Where .env lives: shared/ for zero-downtime sites that share it, else the live code folder. */
        private function env_dir( $user, $domain, $site ) {
            if ( $this->is_zd( $site ) && in_array( '.env', $site['shared_paths'] ?? [], true ) ) {
                return $this->site_path( $user, $domain ) . '/shared';
            }
            return $this->app_path( $user, $domain, $site );
        }

        private function env_get( $user, $domain ) {
            $site = $this->get_record( $user, $domain );
            $path = $this->env_dir( $user, $domain, $site );
            $code = $this->app_path( $user, $domain, $site );
            if ( ! is_dir( $path ) ) $path = $code;
            if ( ! is_dir( $path ) ) return [ 'exists' => false, 'content' => '', 'example' => '' ];
            [ $rc, $out ] = $this->run_as( $user, [ '/bin/sh', '-c', '[ -f .env ] && head -c 262144 .env' ], $this->user_env( $user ), $path, 15 );
            $example = '';
            if ( $rc !== 0 ) {
                [ $rc2, $example ] = $this->run_as( $user, [ '/bin/sh', '-c', '[ -f .env.example ] && head -c 262144 .env.example' ], $this->user_env( $user ), $code, 15 );
                if ( $rc2 !== 0 ) $example = '';
            }
            return [ 'exists' => $rc === 0, 'content' => $rc === 0 ? $out : '', 'example' => $example ];
        }

        private function env_save( $user, $domain, $in ) {
            $site = $this->get_record( $user, $domain );
            $content = str_replace( "\r\n", "\n", (string) ( $in['content'] ?? '' ) );
            if ( strlen( $content ) > 256 * 1024 || strpos( $content, "\0" ) !== false ) throw new Exception( 'The file is too large or contains invalid characters.' );
            if ( $content !== '' && substr( $content, -1 ) !== "\n" ) $content .= "\n";
            $path = $this->env_dir( $user, $domain, $site );
            if ( ! is_dir( $path ) ) {
                $this->run_as( $user, [ 'mkdir', '-p', '--', $path ], $this->user_env( $user ), $this->site_path( $user, $domain ), 15 );
            }
            [ $rc, $out ] = $this->run_as( $user, [ '/bin/sh', '-c', 'umask 077; cat > .env.hcpp-tmp && chmod 640 .env.hcpp-tmp && mv -f .env.hcpp-tmp .env' ], $this->user_env( $user ), $path, 15, $content );
            if ( $rc !== 0 ) throw new Exception( 'Could not save .env: ' . $out );
            if ( $site['runtime'] === 'node' && ! empty( $site['started'] ) && ! empty( $in['restart'] ) ) {
                $this->supervisorctl( [ 'restart', $this->program( $user, $site['id'] ) ] );
            }
            return true;
        }

        private function app_ctl( $user, $domain, $op ) {
            $site = $this->get_record( $user, $domain );
            if ( $site['runtime'] !== 'node' ) throw new Exception( 'This site has no Node server.' );
            if ( ! in_array( $op, [ 'start', 'stop', 'restart' ], true ) ) throw new Exception( 'Unknown operation.' );
            if ( $op !== 'stop' && $this->user_suspended( $user ) ) throw new Exception( 'This user is suspended.' );
            $site = $this->update_record( $user, $domain, function ( &$s ) use ( $op ) {
                $s['started'] = $op !== 'stop';
                return $s;
            } );
            $this->write_app_conf( $user, $domain, $site );
            [ , $out ] = $this->supervisorctl( [ $op, $this->program( $user, $site['id'] ) ] );
            return [ 'output' => trim( $out ) ];
        }

        private function app_log( $user, $domain ) {
            $site = $this->get_record( $user, $domain );
            $file = $this->app_log_file( $user, $site['id'] );
            return is_file( $file ) && ! is_link( $file ) ? $this->read_tail( $file, 200 * 1024 ) : '';
        }

        /** The user's SSH public key, to add as a deploy key for private repositories. */
        private function deploy_key( $user, $create ) {
            $env = $this->user_env( $user );
            $home = "/home/$user";
            foreach ( [ 'id_ed25519.pub', 'id_rsa.pub', 'id_ecdsa.pub' ] as $k ) {
                [ $rc, $out ] = $this->run_as( $user, [ 'cat', "$home/.ssh/$k" ], $env, $home, 10 );
                if ( $rc === 0 && preg_match( '/^(ssh-|ecdsa-)\S+ \S+/', $out ) ) return [ 'key' => $out, 'file' => "~/.ssh/$k" ];
            }
            if ( ! $create ) return [ 'key' => '', 'file' => '' ];
            $this->assert_shell( $user );
            $host = trim( (string) gethostname() );
            $this->run_as( $user, [ '/bin/sh', '-c', 'umask 077; mkdir -p "$HOME/.ssh"' ], $env, $home, 10 );
            [ $rc, $out ] = $this->run_as( $user, [ 'ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', "$user@$host", '-f', "$home/.ssh/id_ed25519" ], $env, $home, 30 );
            if ( $rc !== 0 ) throw new Exception( 'Could not create a key: ' . $out );
            return $this->deploy_key( $user, false );
        }

        /* ------------------------------------------------------------------ */
        /* Helpers                                                             */
        /* ------------------------------------------------------------------ */

        private function read_tail( $file, $max ) {
            $size = filesize( $file );
            $fh = fopen( $file, 'r' );
            if ( $size > $max ) fseek( $fh, $size - $max );
            $text = stream_get_contents( $fh );
            fclose( $fh );
            if ( $size > $max ) $text = "[...]\n" . substr( $text, strpos( $text, "\n" ) + 1 );
            return mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
        }

        private function tail( $text, $n ) {
            return strlen( $text ) > $n ? '...' . substr( $text, -$n ) : $text;
        }
    }

    global $hcpp;
    $hcpp->register_plugin( HcppSites::class );
}
