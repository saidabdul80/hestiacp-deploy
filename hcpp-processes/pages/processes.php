<?php
/**
 * Processes page: background processes (supervisor) and scheduler (Hestia cron) for the
 * logged-in Hestia user's own web domains. Rendered inside the Hestia UI by Pluginable.
 */

$pu = ( isset( $_SESSION['look'] ) && $_SESSION['look'] !== '' ) ? $_SESSION['look'] : ( $_SESSION['user'] ?? '' );
if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $pu ) ) {
	echo '<div class="container"><p>Invalid user.</p></div>';
	return;
}

$h = function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); };
$self = '/list/web/?p=processes';

/** Call the root side of the plugin; returns [ok, data|error]. */
$invoke = function ( $action, ...$extra ) use ( $pu ) {
	$cmd = '/usr/bin/sudo /usr/local/hestia/bin/v-invoke-plugin ' . escapeshellarg( $action ) . ' ' . escapeshellarg( $pu );
	foreach ( $extra as $e ) $cmd .= ' ' . escapeshellarg( (string) $e );
	$out = (string) shell_exec( $cmd . ' 2>/dev/null' );
	$pos = strrpos( $out, '@@HCPP_PROCESSES@@' );
	if ( $pos === false ) return [ false, 'The Processes plugin did not respond.' ];
	$res = json_decode( trim( substr( $out, $pos + strlen( '@@HCPP_PROCESSES@@' ) ) ), true );
	if ( ! is_array( $res ) ) return [ false, 'The Processes plugin returned an invalid response.' ];
	return $res['ok'] ? [ true, $res['data'] ] : [ false, $res['error'] ];
};

/** Run a Hestia command for this user; returns [exit code, output]. */
$hestia = function ( $bin, ...$args ) use ( $pu ) {
	$cmd = '/usr/bin/sudo /usr/local/hestia/bin/' . $bin . ' ' . escapeshellarg( $pu );
	foreach ( $args as $a ) $cmd .= ' ' . escapeshellarg( (string) $a );
	exec( $cmd . ' 2>&1', $out, $rc );
	return [ $rc, trim( implode( "\n", $out ) ) ];
};

$flash = function ( $type, $msg, $output = null ) {
	$_SESSION['hcpp_processes_flash'] = [ 'type' => $type, 'msg' => $msg, 'output' => $output ];
};
$redirect = function ( $query = '' ) use ( $self ) {
	header( 'Location: ' . $self . $query );
	exit();
};

// The user's web domains and the PHP binaries on the server.
$domains = [];
[ $rc, $json ] = $hestia( 'v-list-web-domains', 'json' );
$list = json_decode( $json, true );
if ( is_array( $list ) ) $domains = array_keys( $list );
$php_bins = array_merge( [ '/usr/bin/php' ], glob( '/usr/bin/php[0-9].[0-9]' ) ?: [] );

/* ---------------------------------------------------------------------- */
/* Handle form posts                                                       */
/* ---------------------------------------------------------------------- */

if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['hcpp_action'] ) ) {
	if ( empty( $_POST['token'] ) || empty( $_SESSION['token'] ) || ! hash_equals( (string) $_SESSION['token'], (string) $_POST['token'] ) ) {
		$flash( 'error', 'Your session expired. Please try again.' );
		$redirect();
	}
	$act = (string) $_POST['hcpp_action'];

	if ( $act === 'save_process' ) {
		$payload = [
			'id'           => (int) ( $_POST['id'] ?? 0 ),
			'name'         => (string) ( $_POST['name'] ?? '' ),
			'domain'       => (string) ( $_POST['domain'] ?? '' ),
			'dir'          => (string) ( $_POST['dir'] ?? '' ),
			'command'      => (string) ( $_POST['command'] ?? '' ),
			'numprocs'     => (int) ( $_POST['numprocs'] ?? 1 ),
			'stopwaitsecs' => (int) ( $_POST['stopwaitsecs'] ?? 60 ),
			'enabled'      => ! empty( $_POST['enabled'] ),
		];
		[ $ok, $res ] = $invoke( 'processes_save', base64_encode( json_encode( $payload ) ) );
		if ( $ok ) {
			$flash( 'ok', $payload['id'] ? 'Process updated.' : 'Process created.' );
			$redirect();
		}
		$_SESSION['hcpp_processes_form'] = $payload;
		$flash( 'error', $res );
		$redirect( '&view=process' . ( $payload['id'] ? '&id=' . $payload['id'] : '' ) );
	}

	if ( $act === 'ctl' ) {
		$op = (string) ( $_POST['op'] ?? '' );
		[ $ok, $res ] = $invoke( 'processes_ctl', (int) ( $_POST['id'] ?? 0 ), $op );
		$done = [ 'start' => 'started', 'stop' => 'stopped', 'restart' => 'restarted' ][ $op ] ?? 'updated';
		$flash( $ok ? 'ok' : 'error', $ok ? "Process $done." : $res );
		$redirect();
	}

	if ( $act === 'delete_process' ) {
		[ $ok, $res ] = $invoke( 'processes_delete', (int) ( $_POST['id'] ?? 0 ) );
		$flash( $ok ? 'ok' : 'error', $ok ? 'Process deleted.' : $res );
		$redirect();
	}

	if ( $act === 'clear_log' ) {
		$id = (int) ( $_POST['id'] ?? 0 );
		[ $ok, $res ] = $invoke( 'processes_clear_log', $id );
		$flash( $ok ? 'ok' : 'error', $ok ? 'Log cleared.' : $res );
		$redirect( '&view=log&id=' . $id );
	}

	if ( $act === 'add_schedule' ) {
		$domain = (string) ( $_POST['domain'] ?? '' );
		$kind = (string) ( $_POST['kind'] ?? 'laravel' );
		$dir = trim( (string) ( $_POST['dir'] ?? '' ), " \t/" );
		if ( $dir === '' ) $dir = 'public_html';
		$php = (string) ( $_POST['php'] ?? '/usr/bin/php' );
		$freq = (string) ( $_POST['freq'] ?? '* * * * *' );
		if ( $freq === 'custom' ) {
			$freq = trim( preg_replace( '/\s+/', ' ', (string) ( $_POST['cron'] ?? '' ) ) );
		}
		$fields = explode( ' ', $freq );
		$error = '';
		if ( ! in_array( $domain, $domains, true ) ) {
			$error = 'Choose one of your web domains.';
		} elseif ( ! preg_match( '#^[A-Za-z0-9._/-]+$#', $dir ) || preg_match( '#(^|/)\.\.(/|$)#', $dir ) ) {
			$error = 'The folder may only contain letters, numbers, dots, dashes, underscores and slashes.';
		} elseif ( ! in_array( $php, $php_bins, true ) ) {
			$error = 'Choose a PHP version.';
		} elseif ( count( $fields ) !== 5 ) {
			$error = 'The schedule must have 5 fields: minute hour day month weekday.';
		}
		$path = "/home/$pu/web/$domain/$dir";
		if ( $kind === 'laravel' ) {
			$command = "cd $path && $php artisan schedule:run >> storage/logs/scheduler.log 2>&1";
		} else {
			$custom = trim( (string) ( $_POST['command'] ?? '' ) );
			if ( $custom === '' && ! $error ) $error = 'The command is required.';
			$command = "cd $path && $custom";
		}
		if ( ! $error ) {
			[ $rc, $out ] = $hestia( 'v-add-cron-job', $fields[0], $fields[1], $fields[2], $fields[3], $fields[4], $command );
			if ( $rc === 0 ) {
				$flash( 'ok', 'Schedule added.' );
				$redirect();
			}
			$error = $out !== '' ? $out : 'Hestia could not add the cron job.';
		}
		$_SESSION['hcpp_processes_form'] = $_POST;
		$flash( 'error', $error );
		$redirect( '&view=schedule' );
	}

	if ( $act === 'cron' ) {
		$job = (int) ( $_POST['job'] ?? 0 );
		$op = (string) ( $_POST['op'] ?? '' );
		if ( $op === 'run' ) {
			[ $ok, $res ] = $invoke( 'processes_cron_run', $job );
			if ( $ok ) {
				$msg = $res['timed_out'] ? 'The job was stopped after 60 seconds.' : 'The job finished with exit code ' . (int) $res['exit'] . '.';
				$flash( $res['exit'] === 0 ? 'ok' : 'error', $msg, $res['output'] );
			} else {
				$flash( 'error', $res );
			}
			$redirect();
		}
		$bins = [ 'suspend' => 'v-suspend-cron-job', 'unsuspend' => 'v-unsuspend-cron-job', 'delete' => 'v-delete-cron-job' ];
		if ( isset( $bins[ $op ] ) ) {
			[ $rc, $out ] = $hestia( $bins[ $op ], $job );
			$flash( $rc === 0 ? 'ok' : 'error', $rc === 0 ? 'Schedule ' . ( $op === 'delete' ? 'deleted' : $op . 'ed' ) . '.' : ( $out ?: 'Hestia could not update the cron job.' ) );
		}
		$redirect();
	}

	$redirect();
}

/* ---------------------------------------------------------------------- */
/* Shared bits                                                             */
/* ---------------------------------------------------------------------- */

$view = (string) ( $_GET['view'] ?? '' );
$msg = $_SESSION['hcpp_processes_flash'] ?? null;
unset( $_SESSION['hcpp_processes_flash'] );
$token = $h( $_SESSION['token'] ?? '' );

$show_flash = function () use ( $msg, $h ) {
	if ( ! $msg ) return;
	$cls = $msg['type'] === 'ok' ? 'alert-success' : 'alert-danger';
	$icon = $msg['type'] === 'ok' ? 'fa-circle-check' : 'fa-circle-exclamation';
	echo '<div class="alert ' . $cls . ' u-mb20" role="alert"><i class="fas ' . $icon . '"></i><p>' . $h( $msg['msg'] ) . '</p></div>';
	if ( isset( $msg['output'] ) && $msg['output'] !== null ) {
		echo '<pre class="u-mb20" style="max-height:300px;overflow:auto;padding:10px;background:#111;color:#ddd;border-radius:4px;white-space:pre-wrap;">' . ( $msg['output'] === '' ? '(no output)' : $h( $msg['output'] ) ) . '</pre>';
	}
};

$post_button = function ( $fields, $icon, $title, $confirm = '' ) use ( $self, $token, $h ) {
	$html = '<form method="post" action="' . $h( $self ) . '" style="display:inline"';
	if ( $confirm !== '' ) $html .= ' onsubmit="return confirm(' . $h( json_encode( $confirm ) ) . ')"';
	$html .= '><input type="hidden" name="token" value="' . $token . '">';
	foreach ( $fields as $k => $v ) $html .= '<input type="hidden" name="' . $h( $k ) . '" value="' . $h( $v ) . '">';
	$html .= '<button type="submit" class="units-table-row-action-link" title="' . $h( $title ) . '" style="background:none;border:0;cursor:pointer;padding:0 6px;">';
	$html .= '<i class="fas ' . $h( $icon ) . '"></i><span class="u-hide-desktop">' . $h( $title ) . '</span></button></form>';
	return $html;
};

/* ---------------------------------------------------------------------- */
/* View: add or edit a process                                             */
/* ---------------------------------------------------------------------- */

if ( $view === 'process' ) {
	$id = (int) ( $_GET['id'] ?? 0 );
	$f = [ 'id' => 0, 'name' => '', 'domain' => $domains[0] ?? '', 'dir' => 'public_html', 'command' => '', 'numprocs' => 1, 'stopwaitsecs' => 60, 'enabled' => true ];
	if ( $id ) {
		[ $ok, $all ] = $invoke( 'processes_list' );
		foreach ( $ok ? $all : [] as $d ) {
			if ( (int) $d['id'] === $id ) $f = array_merge( $f, $d );
		}
	}
	if ( isset( $_SESSION['hcpp_processes_form'] ) ) {
		$f = array_merge( $f, $_SESSION['hcpp_processes_form'] );
		unset( $_SESSION['hcpp_processes_form'] );
	}
	?>
	<div class="toolbar">
		<div class="toolbar-inner">
			<div class="toolbar-buttons">
				<a class="button button-secondary button-back" href="<?= $h( $self ) ?>"><i class="fas fa-arrow-left icon-blue"></i>Back</a>
			</div>
			<div class="toolbar-buttons">
				<button type="submit" class="button" form="main-form"><i class="fas fa-floppy-disk icon-purple"></i>Save</button>
			</div>
		</div>
	</div>
	<div class="container">
		<form id="main-form" method="post" action="<?= $h( $self ) ?>">
			<input type="hidden" name="token" value="<?= $token ?>">
			<input type="hidden" name="hcpp_action" value="save_process">
			<input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
			<div class="form-container">
				<h1 class="u-mb20"><?= $f['id'] ? 'Edit Process' : 'Add Process' ?></h1>
				<?php $show_flash(); ?>
				<?php if ( ! $f['id'] ) { ?>
				<div class="u-mb10">
					<label for="preset" class="form-label">Preset</label>
					<select class="form-select" id="preset">
						<option value="">Custom command</option>
						<option value="queue:work --sleep=3 --tries=3 --timeout=90" data-wait="3600" data-name="Queue worker">Laravel queue worker</option>
						<option value="horizon" data-wait="3600" data-name="Horizon">Laravel Horizon</option>
						<option value="reverb:start" data-wait="60" data-name="Reverb">Laravel Reverb</option>
						<option value="pulse:check" data-wait="60" data-name="Pulse">Laravel Pulse</option>
					</select>
				</div>
				<div class="u-mb10">
					<label for="php" class="form-label">PHP version for presets</label>
					<select class="form-select" id="php">
						<?php foreach ( $php_bins as $b ) { ?><option value="<?= $h( $b ) ?>"><?= $h( $b ) ?></option><?php } ?>
					</select>
				</div>
				<?php } ?>
				<div class="u-mb10">
					<label for="domain" class="form-label">Site</label>
					<select class="form-select" name="domain" id="domain">
						<?php foreach ( $domains as $d ) { ?>
							<option value="<?= $h( $d ) ?>" <?= $d === $f['domain'] ? 'selected' : '' ?>><?= $h( $d ) ?></option>
						<?php } ?>
					</select>
				</div>
				<div class="u-mb10">
					<label for="dir" class="form-label">Folder <span class="hint">(inside the site folder, usually public_html)</span></label>
					<input type="text" class="form-control" name="dir" id="dir" value="<?= $h( $f['dir'] ) ?>">
				</div>
				<div class="u-mb10">
					<label for="command" class="form-label">Command <span class="hint">(run directly, not through a shell)</span></label>
					<input type="text" class="form-control" name="command" id="command" value="<?= $h( $f['command'] ) ?>" placeholder="/usr/bin/php artisan queue:work">
				</div>
				<div class="u-mb10">
					<label for="name" class="form-label">Name <span class="hint">(optional)</span></label>
					<input type="text" class="form-control" name="name" id="name" value="<?= $h( $f['name'] ) ?>">
				</div>
				<div class="u-mb10">
					<label for="numprocs" class="form-label">Processes <span class="hint">(copies to run, 1-10)</span></label>
					<input type="number" min="1" max="10" class="form-control" name="numprocs" id="numprocs" value="<?= (int) $f['numprocs'] ?>">
				</div>
				<div class="u-mb10">
					<label for="stopwaitsecs" class="form-label">Stop wait seconds <span class="hint">(time to finish current work before it is killed)</span></label>
					<input type="number" min="1" max="86400" class="form-control" name="stopwaitsecs" id="stopwaitsecs" value="<?= (int) $f['stopwaitsecs'] ?>">
				</div>
				<div class="form-check u-mb10">
					<input class="form-check-input" type="checkbox" name="enabled" id="enabled" value="1" <?= $f['enabled'] ? 'checked' : '' ?>>
					<label for="enabled">Running (starts now and after reboots)</label>
				</div>
			</div>
		</form>
	</div>
	<script>
	(function () {
		var preset = document.getElementById('preset'), php = document.getElementById('php');
		if (!preset) return;
		function fill() {
			var o = preset.options[preset.selectedIndex];
			if (!o.value) return;
			document.getElementById('command').value = php.value + ' artisan ' + o.value;
			document.getElementById('stopwaitsecs').value = o.getAttribute('data-wait');
			var name = document.getElementById('name');
			if (!name.value || name.getAttribute('data-auto')) { name.value = o.getAttribute('data-name'); name.setAttribute('data-auto', '1'); }
		}
		preset.addEventListener('change', fill);
		php.addEventListener('change', fill);
	})();
	</script>
	<?php
	return;
}

/* ---------------------------------------------------------------------- */
/* View: process log                                                       */
/* ---------------------------------------------------------------------- */

if ( $view === 'log' ) {
	$id = (int) ( $_GET['id'] ?? 0 );
	[ $ok, $log ] = $invoke( 'processes_log', $id );
	?>
	<div class="toolbar">
		<div class="toolbar-inner">
			<div class="toolbar-buttons">
				<a class="button button-secondary button-back" href="<?= $h( $self ) ?>"><i class="fas fa-arrow-left icon-blue"></i>Back</a>
				<a class="button button-secondary" href="<?= $h( $self . '&view=log&id=' . $id ) ?>"><i class="fas fa-rotate-right icon-green"></i>Refresh</a>
			</div>
			<div class="toolbar-buttons">
				<form method="post" action="<?= $h( $self ) ?>" onsubmit="return confirm('Clear this log?')">
					<input type="hidden" name="token" value="<?= $token ?>">
					<input type="hidden" name="hcpp_action" value="clear_log">
					<input type="hidden" name="id" value="<?= $id ?>">
					<button type="submit" class="button button-secondary"><i class="fas fa-eraser icon-red"></i>Clear log</button>
				</form>
			</div>
		</div>
	</div>
	<div class="container">
		<h1 class="u-mb20">Process log</h1>
		<?php $show_flash(); ?>
		<?php if ( ! $ok ) { ?>
			<div class="alert alert-danger" role="alert"><i class="fas fa-circle-exclamation"></i><p><?= $h( $log ) ?></p></div>
		<?php } else { ?>
			<pre id="hcpp-log" style="height:70vh;overflow:auto;padding:12px;background:#111;color:#ddd;border-radius:4px;white-space:pre-wrap;"><?= $log === '' ? '(empty)' : $h( $log ) ?></pre>
			<script>var l = document.getElementById('hcpp-log'); l.scrollTop = l.scrollHeight;</script>
		<?php } ?>
	</div>
	<?php
	return;
}

/* ---------------------------------------------------------------------- */
/* View: add a schedule                                                    */
/* ---------------------------------------------------------------------- */

if ( $view === 'schedule' ) {
	$f = [ 'domain' => $domains[0] ?? '', 'kind' => 'laravel', 'dir' => 'public_html', 'php' => '/usr/bin/php', 'freq' => '* * * * *', 'cron' => '', 'command' => '' ];
	if ( isset( $_SESSION['hcpp_processes_form'] ) ) {
		$f = array_merge( $f, array_intersect_key( $_SESSION['hcpp_processes_form'], $f ) );
		unset( $_SESSION['hcpp_processes_form'] );
	}
	$freqs = [
		'* * * * *'    => 'Every minute',
		'*/5 * * * *'  => 'Every 5 minutes',
		'*/15 * * * *' => 'Every 15 minutes',
		'0 * * * *'    => 'Hourly',
		'0 0 * * *'    => 'Daily at midnight',
		'0 0 * * 0'    => 'Weekly (Sunday midnight)',
		'0 0 1 * *'    => 'Monthly (1st, midnight)',
		'custom'       => 'Custom cron expression',
	];
	?>
	<div class="toolbar">
		<div class="toolbar-inner">
			<div class="toolbar-buttons">
				<a class="button button-secondary button-back" href="<?= $h( $self ) ?>"><i class="fas fa-arrow-left icon-blue"></i>Back</a>
			</div>
			<div class="toolbar-buttons">
				<button type="submit" class="button" form="main-form"><i class="fas fa-floppy-disk icon-purple"></i>Save</button>
			</div>
		</div>
	</div>
	<div class="container">
		<form id="main-form" method="post" action="<?= $h( $self ) ?>">
			<input type="hidden" name="token" value="<?= $token ?>">
			<input type="hidden" name="hcpp_action" value="add_schedule">
			<div class="form-container">
				<h1 class="u-mb20">Add Schedule</h1>
				<?php $show_flash(); ?>
				<div class="u-mb10">
					<label for="kind" class="form-label">Type</label>
					<select class="form-select" name="kind" id="kind">
						<option value="laravel" <?= $f['kind'] === 'laravel' ? 'selected' : '' ?>>Laravel scheduler (artisan schedule:run)</option>
						<option value="custom" <?= $f['kind'] === 'custom' ? 'selected' : '' ?>>Custom command</option>
					</select>
				</div>
				<div class="u-mb10">
					<label for="domain" class="form-label">Site</label>
					<select class="form-select" name="domain" id="domain">
						<?php foreach ( $domains as $d ) { ?>
							<option value="<?= $h( $d ) ?>" <?= $d === $f['domain'] ? 'selected' : '' ?>><?= $h( $d ) ?></option>
						<?php } ?>
					</select>
				</div>
				<div class="u-mb10">
					<label for="dir" class="form-label">Folder <span class="hint">(the command runs from here)</span></label>
					<input type="text" class="form-control" name="dir" id="dir" value="<?= $h( $f['dir'] ) ?>">
				</div>
				<div class="u-mb10 js-laravel">
					<label for="php" class="form-label">PHP version</label>
					<select class="form-select" name="php" id="php">
						<?php foreach ( $php_bins as $b ) { ?><option value="<?= $h( $b ) ?>" <?= $b === $f['php'] ? 'selected' : '' ?>><?= $h( $b ) ?></option><?php } ?>
					</select>
				</div>
				<div class="u-mb10 js-custom">
					<label for="command" class="form-label">Command <span class="hint">(run by the shell, as you)</span></label>
					<input type="text" class="form-control" name="command" id="command" value="<?= $h( $f['command'] ) ?>">
				</div>
				<div class="u-mb10">
					<label for="freq" class="form-label">Frequency</label>
					<select class="form-select" name="freq" id="freq">
						<?php foreach ( $freqs as $k => $v ) { ?><option value="<?= $h( $k ) ?>" <?= $k === $f['freq'] ? 'selected' : '' ?>><?= $h( $v ) ?></option><?php } ?>
					</select>
				</div>
				<div class="u-mb10 js-cron">
					<label for="cron" class="form-label">Cron expression <span class="hint">(minute hour day month weekday)</span></label>
					<input type="text" class="form-control" name="cron" id="cron" value="<?= $h( $f['cron'] ) ?>" placeholder="30 2 * * 1-5">
				</div>
				<p class="hint">Server time: <?= $h( date( 'd M Y, H:i T' ) ) ?>. Schedules are Hestia cron jobs, so they also appear in the CRON tab.</p>
			</div>
		</form>
	</div>
	<script>
	(function () {
		var kind = document.getElementById('kind'), freq = document.getElementById('freq');
		function sync() {
			var laravel = kind.value === 'laravel';
			document.querySelector('.js-laravel').style.display = laravel ? '' : 'none';
			document.querySelector('.js-custom').style.display = laravel ? 'none' : '';
			document.querySelector('.js-cron').style.display = freq.value === 'custom' ? '' : 'none';
		}
		kind.addEventListener('change', sync);
		freq.addEventListener('change', sync);
		sync();
	})();
	</script>
	<?php
	return;
}

/* ---------------------------------------------------------------------- */
/* Default view: lists                                                     */
/* ---------------------------------------------------------------------- */

[ $ok_list, $daemons ] = $invoke( 'processes_list' );
[ $rc, $cron_json ] = $hestia( 'v-list-cron-jobs', 'json' );
$crons = json_decode( $cron_json, true );
if ( ! is_array( $crons ) ) $crons = [];

$state_badge = function ( $d ) {
	$states = array_column( $d['status'] ?? [], 'state' );
	if ( ! $d['enabled'] ) return [ 'fa-circle-stop', 'icon-gray', 'Stopped' ];
	if ( ! $states ) return [ 'fa-circle-question', 'icon-orange', 'Unknown' ];
	$bad = array_intersect( $states, [ 'FATAL', 'BACKOFF', 'EXITED', 'UNKNOWN' ] );
	if ( $bad ) return [ 'fa-circle-xmark', 'icon-red', implode( ', ', array_unique( $states ) ) ];
	if ( count( array_unique( $states ) ) === 1 && $states[0] === 'RUNNING' ) return [ 'fa-circle-check', 'icon-green', 'Running' ];
	return [ 'fa-circle-half-stroke', 'icon-orange', implode( ', ', array_unique( $states ) ) ];
};
?>
<div class="toolbar">
	<div class="toolbar-inner">
		<div class="toolbar-buttons">
			<a class="button button-secondary button-back" href="/list/web/"><i class="fas fa-arrow-left icon-blue"></i>Web</a>
			<a class="button button-secondary" href="<?= $h( $self . '&view=process' ) ?>"><i class="fas fa-circle-plus icon-green"></i>Add Process</a>
			<a class="button button-secondary" href="<?= $h( $self . '&view=schedule' ) ?>"><i class="fas fa-circle-plus icon-green"></i>Add Schedule</a>
			<a class="button button-secondary" href="<?= $h( $self ) ?>"><i class="fas fa-rotate-right icon-green"></i>Refresh</a>
		</div>
	</div>
</div>
<div class="container">
	<?php $show_flash(); ?>

	<h2 class="u-mb10" style="font-size:1.2em;font-weight:600;"><i class="fas fa-gears u-mr5"></i>Background processes</h2>
	<?php if ( ! $ok_list ) { ?>
		<div class="alert alert-danger u-mb20" role="alert"><i class="fas fa-circle-exclamation"></i><p><?= $h( $daemons ) ?></p></div>
	<?php } elseif ( ! $daemons ) { ?>
		<p class="u-mb20">No background processes yet. Use <b>Add Process</b> to run a queue worker or any long-running command for one of your sites.</p>
	<?php } else { ?>
	<div class="units-table u-mb20">
		<div class="units-table-header">
			<div class="units-table-cell">Name</div>
			<div class="units-table-cell"></div>
			<div class="units-table-cell">Site</div>
			<div class="units-table-cell">Command</div>
			<div class="units-table-cell u-text-center">Processes</div>
			<div class="units-table-cell">Status</div>
		</div>
		<?php foreach ( $daemons as $d ) {
			[ $icon, $color, $label ] = $state_badge( $d );
			$infos = array_filter( array_column( $d['status'] ?? [], 'info' ) );
			?>
			<div class="units-table-row <?= $d['enabled'] ? '' : 'disabled' ?>">
				<div class="units-table-cell units-table-heading-cell u-text-bold">
					<a href="<?= $h( $self . '&view=process&id=' . (int) $d['id'] ) ?>" title="Edit"><?= $h( $d['name'] ) ?></a>
				</div>
				<div class="units-table-cell">
					<ul class="units-table-row-actions">
						<li class="units-table-row-action"><a class="units-table-row-action-link" href="<?= $h( $self . '&view=process&id=' . (int) $d['id'] ) ?>" title="Edit"><i class="fas fa-pencil icon-orange"></i><span class="u-hide-desktop">Edit</span></a></li>
						<li class="units-table-row-action"><a class="units-table-row-action-link" href="<?= $h( $self . '&view=log&id=' . (int) $d['id'] ) ?>" title="Log"><i class="fas fa-file-lines icon-blue"></i><span class="u-hide-desktop">Log</span></a></li>
						<?php if ( $d['enabled'] ) { ?>
							<li class="units-table-row-action"><?= $post_button( [ 'hcpp_action' => 'ctl', 'op' => 'restart', 'id' => $d['id'] ], 'fa-rotate icon-green', 'Restart' ) ?></li>
							<li class="units-table-row-action"><?= $post_button( [ 'hcpp_action' => 'ctl', 'op' => 'stop', 'id' => $d['id'] ], 'fa-stop icon-highlight', 'Stop', 'Stop this process? It stays stopped, also after a reboot, until you start it.' ) ?></li>
						<?php } else { ?>
							<li class="units-table-row-action"><?= $post_button( [ 'hcpp_action' => 'ctl', 'op' => 'start', 'id' => $d['id'] ], 'fa-play icon-green', 'Start' ) ?></li>
						<?php } ?>
						<li class="units-table-row-action"><?= $post_button( [ 'hcpp_action' => 'delete_process', 'id' => $d['id'] ], 'fa-trash icon-red', 'Delete', 'Delete this process? It will be stopped and its log removed.' ) ?></li>
					</ul>
				</div>
				<div class="units-table-cell"><span class="u-hide-desktop u-text-bold">Site: </span><?= $h( $d['domain'] ) ?></div>
				<div class="units-table-cell" style="word-break:break-all;"><span class="u-hide-desktop u-text-bold">Command: </span><code><?= $h( $d['command'] ) ?></code><br><small><?= $h( $d['dir'] ) ?></small></div>
				<div class="units-table-cell u-text-center-desktop"><span class="u-hide-desktop u-text-bold">Processes: </span><?= (int) $d['numprocs'] ?></div>
				<div class="units-table-cell">
					<i class="fas <?= $h( $icon ) ?> <?= $h( $color ) ?> u-mr5"></i><?= $h( $label ) ?>
					<?php if ( $d['enabled'] && $infos ) { ?><br><small><?= $h( implode( '; ', $infos ) ) ?></small><?php } ?>
				</div>
			</div>
		<?php } ?>
	</div>
	<?php } ?>

	<h2 class="u-mb10 u-mt20" style="font-size:1.2em;font-weight:600;"><i class="fas fa-clock u-mr5"></i>Scheduler</h2>
	<?php if ( ! $crons ) { ?>
		<p>No schedules yet. Use <b>Add Schedule</b> to run the Laravel scheduler or any command on a timetable.</p>
	<?php } else { ?>
	<div class="units-table">
		<div class="units-table-header">
			<div class="units-table-cell">Command</div>
			<div class="units-table-cell"></div>
			<div class="units-table-cell">Schedule</div>
			<div class="units-table-cell">Status</div>
		</div>
		<?php foreach ( $crons as $job => $c ) {
			$suspended = ( $c['SUSPENDED'] ?? 'no' ) === 'yes';
			$when = implode( ' ', [ $c['MIN'], $c['HOUR'], $c['DAY'], $c['MONTH'], $c['WDAY'] ] );
			?>
			<div class="units-table-row <?= $suspended ? 'disabled' : '' ?>">
				<div class="units-table-cell units-table-heading-cell" style="word-break:break-all;"><code><?= $h( $c['CMD'] ) ?></code></div>
				<div class="units-table-cell">
					<ul class="units-table-row-actions">
						<li class="units-table-row-action"><?= $post_button( [ 'hcpp_action' => 'cron', 'op' => 'run', 'job' => $job ], 'fa-bolt icon-orange', 'Run now', 'Run this job now? The page waits for it to finish (up to 60 seconds).' ) ?></li>
						<?php if ( ! $suspended ) { ?>
							<li class="units-table-row-action"><a class="units-table-row-action-link" href="/edit/cron/?<?= $h( http_build_query( [ 'job' => $job, 'token' => $_SESSION['token'] ?? '' ] ) ) ?>" title="Edit"><i class="fas fa-pencil icon-orange"></i><span class="u-hide-desktop">Edit</span></a></li>
							<li class="units-table-row-action"><?= $post_button( [ 'hcpp_action' => 'cron', 'op' => 'suspend', 'job' => $job ], 'fa-pause icon-highlight', 'Suspend' ) ?></li>
						<?php } else { ?>
							<li class="units-table-row-action"><?= $post_button( [ 'hcpp_action' => 'cron', 'op' => 'unsuspend', 'job' => $job ], 'fa-play icon-green', 'Unsuspend' ) ?></li>
						<?php } ?>
						<li class="units-table-row-action"><?= $post_button( [ 'hcpp_action' => 'cron', 'op' => 'delete', 'job' => $job ], 'fa-trash icon-red', 'Delete', 'Delete this schedule?' ) ?></li>
					</ul>
				</div>
				<div class="units-table-cell"><span class="u-hide-desktop u-text-bold">Schedule: </span><code><?= $h( $when ) ?></code></div>
				<div class="units-table-cell"><?= $suspended ? '<i class="fas fa-circle-pause icon-highlight u-mr5"></i>Suspended' : '<i class="fas fa-circle-check icon-green u-mr5"></i>Active' ?></div>
			</div>
		<?php } ?>
	</div>
	<?php } ?>
</div>
