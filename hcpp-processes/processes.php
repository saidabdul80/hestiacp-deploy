<?php
/**
 * Processes plugin for HestiaCP Pluginable.
 *
 * Background processes are supervisor programs, one config file per process in
 * /etc/supervisor/conf.d/hcpp-<user>-<id>.conf, always run as the Hestia user who owns them,
 * from a folder inside one of that user's web domains. Their definitions are kept in
 * /usr/local/hestia/data/hcpp/processes/<user>.json (root only), so configs can be rebuilt.
 *
 * The scheduler uses Hestia's own cron jobs (v-add-cron-job etc.), so schedules also show in
 * Hestia's CRON tab and are included in Hestia backups.
 *
 * All privileged work runs as root through: v-invoke-plugin processes_<action> <user> [args...]
 * The UI page passes the logged-in user; every action re-validates the user, domain and folder here.
 */

if ( ! class_exists( 'HcppProcesses' ) ) {
    class HcppProcesses {

        const DATA_DIR   = '/usr/local/hestia/data/hcpp/processes';
        const LOG_DIR    = '/var/log/supervisor/hcpp';
        const CONF_DIR   = '/etc/supervisor/conf.d';
        const MARKER     = '@@HCPP_PROCESSES@@';
        const MAX_PER_USER = 20;
        const MAX_NUMPROCS = 10;

        public function __construct() {
            global $hcpp;
            $hcpp->add_custom_page( 'processes', __DIR__ . '/pages/processes.php' );
            $hcpp->add_action( 'hcpp_invoke_plugin', [ $this, 'hcpp_invoke_plugin' ] );
            $hcpp->add_action( 'hcpp_list_web_xpath', [ $this, 'add_toolbar_button' ] );
            $hcpp->add_action( 'hcpp_list_cron_xpath', [ $this, 'add_toolbar_button' ] );
            $hcpp->add_action( 'v_delete_web_domain', [ $this, 'on_delete_web_domain' ] );
            $hcpp->add_action( 'v_delete_user', [ $this, 'on_delete_user' ] );
        }

        /* ------------------------------------------------------------------ */
        /* UI: "Processes" button on the WEB and CRON list pages               */
        /* ------------------------------------------------------------------ */

        public function add_toolbar_button( $xpath ) {
            $buttons = $xpath->query( "//div[contains(concat(' ', normalize-space(@class), ' '), ' toolbar-buttons ')]" )->item( 0 );
            if ( $buttons ) {
                $doc = $xpath->document;
                $a = $doc->createElement( 'a' );
                $a->setAttribute( 'href', '/list/web/?p=processes' );
                $a->setAttribute( 'class', 'button button-secondary' );
                $a->setAttribute( 'title', 'Background processes and scheduler' );
                $i = $doc->createElement( 'i' );
                $i->setAttribute( 'class', 'fas fa-gears icon-purple' );
                $a->appendChild( $i );
                $a->appendChild( $doc->createTextNode( 'Processes' ) );
                $buttons->appendChild( $a );
            }
            return $xpath;
        }

        /* ------------------------------------------------------------------ */
        /* Hestia command hooks: clean up when a domain or user is deleted     */
        /* ------------------------------------------------------------------ */

        public function on_delete_web_domain( $args ) {
            try {
                $user = $args[0] ?? '';
                $domain = $args[1] ?? '';
                if ( $this->valid_user_name( $user ) && is_file( $this->data_file( $user ) ) ) {
                    $data = $this->load( $user );
                    foreach ( $data['daemons'] as $id => $d ) {
                        if ( $d['domain'] === $domain ) {
                            $this->remove_daemon( $user, (int) $id );
                            unset( $data['daemons'][ $id ] );
                        }
                    }
                    $this->store( $user, $data );
                }
            } catch ( Throwable $e ) {
                global $hcpp;
                $hcpp->log( 'processes on_delete_web_domain: ' . $e->getMessage() );
            }
            return $args;
        }

        public function on_delete_user( $args ) {
            try {
                $user = $args[0] ?? '';
                if ( $this->valid_user_name( $user ) && is_file( $this->data_file( $user ) ) ) {
                    $data = $this->load( $user );
                    foreach ( array_keys( $data['daemons'] ) as $id ) {
                        $this->remove_daemon( $user, (int) $id );
                    }
                    @unlink( $this->data_file( $user ) );
                    @rmdir( self::LOG_DIR . '/' . $user );
                }
            } catch ( Throwable $e ) {
                global $hcpp;
                $hcpp->log( 'processes on_delete_user: ' . $e->getMessage() );
            }
            return $args;
        }

        /* ------------------------------------------------------------------ */
        /* Privileged entry point                                              */
        /* ------------------------------------------------------------------ */

        public function hcpp_invoke_plugin( $args ) {
            if ( ! isset( $args[0] ) || strpos( $args[0], 'processes_' ) !== 0 ) {
                return $args;
            }
            $user = $args[1] ?? '';
            try {
                $this->assert_user( $user );
                switch ( $args[0] ) {
                    case 'processes_list':
                        $out = $this->list_daemons( $user );
                        break;
                    case 'processes_save':
                        $out = $this->save_daemon( $user, $this->decode_payload( $args[2] ?? '' ) );
                        break;
                    case 'processes_ctl':
                        $out = $this->ctl( $user, (int) ( $args[2] ?? 0 ), (string) ( $args[3] ?? '' ) );
                        break;
                    case 'processes_delete':
                        $out = $this->delete_daemon( $user, (int) ( $args[2] ?? 0 ) );
                        break;
                    case 'processes_log':
                        $out = $this->read_log( $user, (int) ( $args[2] ?? 0 ) );
                        break;
                    case 'processes_clear_log':
                        $out = $this->clear_log( $user, (int) ( $args[2] ?? 0 ) );
                        break;
                    case 'processes_rebuild':
                        $out = $this->rebuild( $user );
                        break;
                    case 'processes_cron_run':
                        $out = $this->cron_run( $user, (int) ( $args[2] ?? 0 ) );
                        break;
                    default:
                        throw new Exception( 'Unknown action.' );
                }
                echo "\n" . self::MARKER . json_encode( [ 'ok' => true, 'data' => $out ] ) . "\n";
            } catch ( Throwable $e ) {
                echo "\n" . self::MARKER . json_encode( [ 'ok' => false, 'error' => $e->getMessage() ] ) . "\n";
            }
            return $args;
        }

        /* ------------------------------------------------------------------ */
        /* Validation helpers                                                  */
        /* ------------------------------------------------------------------ */

        private function valid_user_name( $user ) {
            return is_string( $user ) && preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $user ) && $user !== 'root';
        }

        private function assert_user( $user ) {
            if ( ! $this->valid_user_name( $user ) ) {
                throw new Exception( 'Invalid user.' );
            }
            if ( ! is_file( "/usr/local/hestia/data/users/$user/user.conf" ) || posix_getpwnam( $user ) === false ) {
                throw new Exception( 'Unknown Hestia user.' );
            }
        }

        private function user_suspended( $user ) {
            $conf = @file_get_contents( "/usr/local/hestia/data/users/$user/user.conf" );
            return is_string( $conf ) && preg_match( "/^SUSPENDED='yes'/m", $conf );
        }

        /** The user's web domains, from Hestia's own records. */
        private function user_domains( $user ) {
            $conf = @file_get_contents( "/usr/local/hestia/data/users/$user/web.conf" );
            if ( ! is_string( $conf ) ) return [];
            preg_match_all( "/^DOMAIN='([^']+)'/m", $conf, $m );
            return $m[1];
        }

        /**
         * Resolve a folder relative to /home/<user>/web/<domain>, refusing anything that leaves it
         * (including through symlinks) or that holds characters unsafe for a supervisor config.
         */
        private function resolve_dir( $user, $domain, $dir ) {
            $base = "/home/$user/web/$domain";
            if ( realpath( $base ) !== $base ) {
                throw new Exception( 'The site folder could not be found.' );
            }
            $dir = trim( (string) $dir, " \t/" );
            if ( $dir === '' ) $dir = 'public_html';
            if ( ! preg_match( '#^[A-Za-z0-9._/-]+$#', $dir ) || preg_match( '#(^|/)\.\.(/|$)#', $dir ) ) {
                throw new Exception( 'The folder may only contain letters, numbers, dots, dashes, underscores and slashes.' );
            }
            $full = realpath( "$base/$dir" );
            if ( $full === false || ! is_dir( $full ) ) {
                throw new Exception( "The folder $dir does not exist in $domain." );
            }
            if ( $full !== $base && strpos( $full, "$base/" ) !== 0 ) {
                throw new Exception( 'The folder must be inside the site folder.' );
            }
            if ( ! preg_match( '#^[A-Za-z0-9._/-]+$#', $full ) ) {
                throw new Exception( 'The folder path contains unsupported characters.' );
            }
            return [ $dir, $full ];
        }

        private function clean_command( $command ) {
            $command = trim( (string) $command );
            if ( $command === '' ) {
                throw new Exception( 'The command is required.' );
            }
            if ( strlen( $command ) > 2000 ) {
                throw new Exception( 'The command is too long.' );
            }
            if ( preg_match( '/[\x00-\x1F\x7F]/', $command ) ) {
                throw new Exception( 'The command must be a single line.' );
            }
            // Supervisor treats " ;" and " #" as the start of a comment, which would silently cut the command.
            if ( preg_match( '/\s[;#]/', $command ) ) {
                throw new Exception( 'The command cannot contain " ;" or " #". It is run directly, not through a shell; to chain commands, put them in a script and run that.' );
            }
            return $command;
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
            $data += [ 'next_id' => 1, 'daemons' => [] ];
            if ( ! is_array( $data['daemons'] ) ) $data['daemons'] = [];
            return $data;
        }

        private function store( $user, $data ) {
            if ( ! is_dir( self::DATA_DIR ) ) {
                mkdir( self::DATA_DIR, 0700, true );
            }
            $file = $this->data_file( $user );
            $tmp = $file . '.' . getmypid();
            file_put_contents( $tmp, json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
            chmod( $tmp, 0600 );
            rename( $tmp, $file );
        }

        /** Serialize all changes for one user. */
        private function with_lock( $user, callable $fn ) {
            if ( ! is_dir( self::DATA_DIR ) ) {
                mkdir( self::DATA_DIR, 0700, true );
            }
            $fh = fopen( self::DATA_DIR . "/.$user.lock", 'c' );
            flock( $fh, LOCK_EX );
            try {
                return $fn();
            } finally {
                flock( $fh, LOCK_UN );
                fclose( $fh );
            }
        }

        /* ------------------------------------------------------------------ */
        /* Supervisor                                                          */
        /* ------------------------------------------------------------------ */

        private function program( $user, $id ) {
            return "hcpp-$user-$id";
        }

        private function conf_file( $user, $id ) {
            return self::CONF_DIR . '/' . $this->program( $user, $id ) . '.conf';
        }

        private function log_file( $user, $id ) {
            return self::LOG_DIR . "/$user/$id.log";
        }

        private function supervisorctl( $args ) {
            $cmd = '/usr/bin/supervisorctl';
            foreach ( $args as $a ) $cmd .= ' ' . escapeshellarg( $a );
            exec( $cmd . ' 2>&1', $out, $rc );
            return [ $rc, implode( "\n", $out ) ];
        }

        private function write_conf( $user, $id, $d ) {
            [ , $full ] = $this->resolve_dir( $user, $d['domain'], $d['dir'] );
            $log_dir = self::LOG_DIR . "/$user";
            if ( ! is_dir( $log_dir ) ) {
                mkdir( $log_dir, 0750, true );
            }
            chmod( self::LOG_DIR, 0750 );
            $program = $this->program( $user, $id );
            // Supervisor expands %(name)s in values, so a literal % must be written as %%.
            $command = str_replace( '%', '%%', $d['command'] );
            $conf  = "; Managed by the HestiaCP Processes plugin. Edit it in the Hestia UI: changes here are overwritten.\n";
            $conf .= "[program:$program]\n";
            $conf .= "process_name=%(program_name)s_%(process_num)02d\n";
            $conf .= "command=$command\n";
            $conf .= "directory=$full\n";
            $conf .= "user=$user\n";
            $conf .= "environment=HOME=\"/home/$user\",USER=\"$user\",LOGNAME=\"$user\"\n";
            $conf .= 'numprocs=' . (int) $d['numprocs'] . "\n";
            $conf .= 'autostart=' . ( $d['enabled'] ? 'true' : 'false' ) . "\n";
            $conf .= "autorestart=true\n";
            $conf .= "startsecs=1\n";
            $conf .= "stopasgroup=true\n";
            $conf .= "killasgroup=true\n";
            $conf .= 'stopwaitsecs=' . (int) $d['stopwaitsecs'] . "\n";
            $conf .= "redirect_stderr=true\n";
            $conf .= 'stdout_logfile=' . $this->log_file( $user, $id ) . "\n";
            $conf .= "stdout_logfile_maxbytes=10MB\n";
            $conf .= "stdout_logfile_backups=3\n";
            $file = $this->conf_file( $user, $id );
            $tmp = $file . '.tmp';
            file_put_contents( $tmp, $conf );
            chmod( $tmp, 0644 );
            rename( $tmp, $file );
        }

        /** Load a new or changed config into supervisor (starts it when enabled). */
        private function apply( $user, $id ) {
            $program = $this->program( $user, $id );
            $this->supervisorctl( [ 'reread' ] );
            [ $rc, $out ] = $this->supervisorctl( [ 'update', $program ] );
            if ( $rc !== 0 && stripos( $out, 'error' ) !== false ) {
                throw new Exception( 'Supervisor could not load the process: ' . trim( $out ) );
            }
        }

        private function remove_daemon( $user, $id ) {
            $program = $this->program( $user, $id );
            $this->supervisorctl( [ 'stop', "$program:*" ] );
            $this->supervisorctl( [ 'remove', $program ] );
            @unlink( $this->conf_file( $user, $id ) );
            foreach ( glob( $this->log_file( $user, $id ) . '*' ) ?: [] as $f ) {
                @unlink( $f );
            }
            $this->supervisorctl( [ 'reread' ] );
        }

        private function status( $user, $id ) {
            $program = $this->program( $user, $id );
            [ , $out ] = $this->supervisorctl( [ 'status', "$program:*" ] );
            $procs = [];
            foreach ( explode( "\n", $out ) as $line ) {
                if ( preg_match( '/^(\S+)\s+([A-Z]+)\s*(.*)$/', trim( $line ), $m ) && strpos( $m[1], "$program:" ) === 0 ) {
                    $procs[] = [ 'name' => $m[1], 'state' => $m[2], 'info' => trim( $m[3] ) ];
                }
            }
            return $procs;
        }

        /* ------------------------------------------------------------------ */
        /* Actions                                                             */
        /* ------------------------------------------------------------------ */

        private function list_daemons( $user ) {
            $data = $this->load( $user );
            $list = [];
            foreach ( $data['daemons'] as $id => $d ) {
                $d['id'] = (int) $id;
                $d['status'] = $this->status( $user, (int) $id );
                $list[] = $d;
            }
            return $list;
        }

        private function save_daemon( $user, $in ) {
            return $this->with_lock( $user, function () use ( $user, $in ) {
                if ( $this->user_suspended( $user ) ) {
                    throw new Exception( 'This user is suspended.' );
                }
                $data = $this->load( $user );
                $id = isset( $in['id'] ) ? (int) $in['id'] : 0;
                if ( $id && ! isset( $data['daemons'][ $id ] ) ) {
                    throw new Exception( 'That process no longer exists.' );
                }
                if ( ! $id && count( $data['daemons'] ) >= self::MAX_PER_USER ) {
                    throw new Exception( 'You have reached the limit of ' . self::MAX_PER_USER . ' processes.' );
                }
                $domain = (string) ( $in['domain'] ?? '' );
                if ( ! in_array( $domain, $this->user_domains( $user ), true ) ) {
                    throw new Exception( 'Choose one of your web domains.' );
                }
                [ $dir ] = $this->resolve_dir( $user, $domain, $in['dir'] ?? '' );
                $command = $this->clean_command( $in['command'] ?? '' );
                $numprocs = (int) ( $in['numprocs'] ?? 1 );
                if ( $numprocs < 1 || $numprocs > self::MAX_NUMPROCS ) {
                    throw new Exception( 'Processes must be between 1 and ' . self::MAX_NUMPROCS . '.' );
                }
                $stopwaitsecs = (int) ( $in['stopwaitsecs'] ?? 60 );
                if ( $stopwaitsecs < 1 || $stopwaitsecs > 86400 ) {
                    throw new Exception( 'Stop wait must be between 1 and 86400 seconds.' );
                }
                $name = trim( preg_replace( '/[\x00-\x1F\x7F]/', '', (string) ( $in['name'] ?? '' ) ) );
                if ( $name === '' ) $name = mb_substr( $command, 0, 60 );
                $name = mb_substr( $name, 0, 80 );

                if ( ! $id ) {
                    $id = (int) $data['next_id'];
                    $data['next_id'] = $id + 1;
                }
                $d = [
                    'name'         => $name,
                    'domain'       => $domain,
                    'dir'          => $dir,
                    'command'      => $command,
                    'numprocs'     => $numprocs,
                    'stopwaitsecs' => $stopwaitsecs,
                    'enabled'      => ! empty( $in['enabled'] ),
                    'updated'      => date( 'Y-m-d H:i:s' ),
                ];
                $this->write_conf( $user, $id, $d );
                $data['daemons'][ $id ] = $d;
                $this->store( $user, $data );
                $this->apply( $user, $id );
                return [ 'id' => $id ];
            } );
        }

        private function ctl( $user, $id, $op ) {
            return $this->with_lock( $user, function () use ( $user, $id, $op ) {
                $data = $this->load( $user );
                if ( ! isset( $data['daemons'][ $id ] ) ) {
                    throw new Exception( 'That process no longer exists.' );
                }
                $d = $data['daemons'][ $id ];
                $program = $this->program( $user, $id );
                if ( $op === 'start' || $op === 'restart' ) {
                    if ( $this->user_suspended( $user ) ) {
                        throw new Exception( 'This user is suspended.' );
                    }
                    if ( ! $d['enabled'] ) {
                        $d['enabled'] = true;
                        $data['daemons'][ $id ] = $d;
                        $this->write_conf( $user, $id, $d );
                        $this->store( $user, $data );
                        $this->apply( $user, $id );
                    }
                    [ $rc, $out ] = $this->supervisorctl( [ $op, "$program:*" ] );
                } elseif ( $op === 'stop' ) {
                    $d['enabled'] = false;
                    $data['daemons'][ $id ] = $d;
                    $this->write_conf( $user, $id, $d );
                    $this->store( $user, $data );
                    [ $rc, $out ] = $this->supervisorctl( [ 'stop', "$program:*" ] );
                    $this->apply( $user, $id );
                } else {
                    throw new Exception( 'Unknown operation.' );
                }
                return [ 'output' => trim( $out ) ];
            } );
        }

        private function delete_daemon( $user, $id ) {
            return $this->with_lock( $user, function () use ( $user, $id ) {
                $data = $this->load( $user );
                if ( ! isset( $data['daemons'][ $id ] ) ) {
                    throw new Exception( 'That process no longer exists.' );
                }
                $this->remove_daemon( $user, $id );
                unset( $data['daemons'][ $id ] );
                $this->store( $user, $data );
                return true;
            } );
        }

        private function read_log( $user, $id ) {
            $data = $this->load( $user );
            if ( ! isset( $data['daemons'][ $id ] ) ) {
                throw new Exception( 'That process no longer exists.' );
            }
            $file = $this->log_file( $user, $id );
            if ( ! is_file( $file ) || is_link( $file ) ) {
                return '';
            }
            $size = filesize( $file );
            $fh = fopen( $file, 'r' );
            $max = 200 * 1024;
            if ( $size > $max ) fseek( $fh, $size - $max );
            $text = stream_get_contents( $fh );
            fclose( $fh );
            if ( $size > $max ) $text = substr( $text, strpos( $text, "\n" ) + 1 );
            return mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
        }

        private function clear_log( $user, $id ) {
            $data = $this->load( $user );
            if ( ! isset( $data['daemons'][ $id ] ) ) {
                throw new Exception( 'That process no longer exists.' );
            }
            // Supervisor writes its logs in append mode, so truncating in place is safe while it runs.
            $file = $this->log_file( $user, $id );
            if ( is_file( $file ) && ! is_link( $file ) ) {
                $fh = fopen( $file, 'r+' );
                ftruncate( $fh, 0 );
                fclose( $fh );
            }
            foreach ( glob( $file . '.[0-9]*' ) ?: [] as $old ) {
                @unlink( $old );
            }
            return true;
        }

        /** Rewrite every supervisor config for the user from the stored definitions (e.g. after a restore). */
        private function rebuild( $user ) {
            return $this->with_lock( $user, function () use ( $user ) {
                $data = $this->load( $user );
                $errors = [];
                foreach ( $data['daemons'] as $id => $d ) {
                    try {
                        $this->write_conf( $user, (int) $id, $d );
                        $this->apply( $user, (int) $id );
                    } catch ( Throwable $e ) {
                        $errors[] = "#$id: " . $e->getMessage();
                    }
                }
                return [ 'errors' => $errors ];
            } );
        }

        /** Run one of the user's Hestia cron jobs now, as that user, and return its output. */
        private function cron_run( $user, $job ) {
            if ( $this->user_suspended( $user ) ) {
                throw new Exception( 'This user is suspended.' );
            }
            $conf = @file_get_contents( "/usr/local/hestia/data/users/$user/cron.conf" );
            if ( ! is_string( $conf ) || ! preg_match( "/^JOB='" . (int) $job . "' .*$/m", $conf, $m ) ) {
                throw new Exception( 'That cron job no longer exists.' );
            }
            if ( ! preg_match( "/ CMD='([^']*)'/", $m[0], $c ) ) {
                throw new Exception( 'Could not read the cron job command.' );
            }
            $cmd = str_replace( [ '%quote%', '%dots%' ], [ "'", ':' ], $c[1] );
            $shell = 'cd ' . escapeshellarg( "/home/$user" ) . ' && ' . $cmd;
            $full = '/usr/bin/timeout 60 /usr/sbin/runuser -u ' . escapeshellarg( $user ) . ' -- /bin/sh -c ' . escapeshellarg( $shell ) . ' 2>&1';
            exec( $full, $out, $rc );
            $text = implode( "\n", $out );
            if ( strlen( $text ) > 64 * 1024 ) $text = substr( $text, -64 * 1024 );
            return [ 'exit' => $rc, 'output' => mb_convert_encoding( $text, 'UTF-8', 'UTF-8' ), 'timed_out' => $rc === 124 ];
        }
    }

    global $hcpp;
    $hcpp->register_plugin( HcppProcesses::class );
}
