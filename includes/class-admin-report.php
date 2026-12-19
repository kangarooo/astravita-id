<?php
defined( 'ABSPATH' ) || exit;

/**
 * Users → Sign-up attempts: one row per browser "journey".
 * Shows temp-email tries, the first and the accepted email, how real the email
 * looks, what the person claimed (16+) and what Smart-ID returned.
 */
final class AVID_Admin_Report {

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'network_admin_menu', array( __CLASS__, 'network_menu' ) );
	}

	public static function menu(): void {
		add_users_page( 'Sign-up attempts', 'Sign-up attempts', 'list_users', 'avid-attempts', array( __CLASS__, 'render' ) );
	}

	public static function network_menu(): void {
		add_submenu_page( 'users.php', 'Sign-up attempts', 'Sign-up attempts', 'manage_network_users', 'avid-attempts', array( __CLASS__, 'render' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'list_users' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- read-only filters.
		$days    = isset( $_GET['days'] ) ? max( 1, min( 365, (int) $_GET['days'] ) ) : 30;
		$flagged = ! empty( $_GET['flagged'] );
		// phpcs:enable
		$rows   = AVID_Attempt_Log::journeys( 500, $days );
		$totals = AVID_Attempt_Log::totals( $days );
		if ( $flagged ) {
			$rows = array_values( array_filter( $rows, static fn( $r ) => $r['flags'] ) );
		}
		$smartid_labels = array(
			'adult'     => 'Verified 16+',
			'under_age' => 'Under age',
			'no_age'    => 'No age data',
			'cancelled' => 'Cancelled',
			'error'     => 'Error',
		);
		?>
		<div class="wrap">
			<h1>Sign-up attempts</h1>
			<p>
				Last <?php echo (int) $days; ?> days:
				<strong><?php echo (int) $totals['journeys']; ?></strong> sign-up visitors ·
				<strong><?php echo (int) $totals['temp_tries']; ?></strong> temp-email tries ·
				<strong><?php echo (int) $totals['temp_then_real']; ?></strong> switched from temp to another email ·
				<strong><?php echo (int) $totals['lied_about_age']; ?></strong> said 16+ but Smart-ID showed under age ·
				<strong><?php echo (int) $totals['verified']; ?></strong> verified with Smart-ID
			</p>
			<form method="get">
				<input type="hidden" name="page" value="avid-attempts">
				<label>Days <input type="number" name="days" value="<?php echo (int) $days; ?>" min="1" max="365" style="width:5em"></label>
				<label><input type="checkbox" name="flagged" value="1" <?php checked( $flagged ); ?>> Only flagged</label>
				<?php submit_button( 'Filter', 'secondary', '', false ); ?>
			</form>
			<p class="description">Data is deleted after <?php echo (int) AVID_Settings::get( 'retention_days' ); ?> days. IP addresses are stored only as hashes.</p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th>Last activity (UTC)</th>
						<th>Tries</th>
						<th>Temp emails</th>
						<th>First email</th>
						<th>Email used after</th>
						<th>Email looks</th>
						<th>Said 16+</th>
						<th>Smart-ID</th>
						<th>Account</th>
						<th>Flags</th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="10">No sign-up attempts yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $r['last_at'] ); ?></td>
						<td><?php echo (int) $r['attempts']; ?></td>
						<td><?php echo (int) $r['temp_tries']; ?></td>
						<td><?php echo esc_html( (string) $r['first_email'] ); ?></td>
						<td><?php echo esc_html( $r['accepted_email'] && $r['accepted_email'] !== $r['first_email'] ? $r['accepted_email'] : '—' ); ?></td>
						<td>
							<?php
							if ( null !== $r['accepted_score'] ) {
								echo esc_html( $r['accepted_label'] . ' (' . $r['accepted_score'] . ')' );
								if ( $r['domain_created'] ) {
									echo '<br><small>' . esc_html( 'Domain since ' . $r['domain_created'] ) . '</small>';
								}
							} else {
								echo '—';
							}
							?>
						</td>
						<td><?php echo esc_html( null === $r['claimed_adult'] ? '—' : ( $r['claimed_adult'] ? 'Yes' : 'No' ) ); ?></td>
						<td><?php echo esc_html( $smartid_labels[ (string) $r['smartid_result'] ] ?? 'Not reached' ); ?></td>
						<td>
							<?php
							if ( $r['user_id'] && get_userdata( $r['user_id'] ) ) {
								printf( '<a href="%s">#%d</a>', esc_url( get_edit_user_link( $r['user_id'] ) ), (int) $r['user_id'] );
							} else {
								echo '—';
							}
							?>
						</td>
						<td><?php echo $r['flags'] ? '<strong>' . implode( '<br>', array_map( 'esc_html', $r['flags'] ) ) . '</strong>' : '—'; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
