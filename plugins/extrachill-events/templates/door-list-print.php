<?php
/**
 * Printable door list (extrachill#2185).
 *
 * Downloaded from the sales report section of the host screen by
 * extrachill_events_door_list_print(). A whole, standalone page: no
 * stylesheet, script, font or image, so it opens with no signal on a phone
 * or prints on paper. One A to Z table per list, the same sections as the
 * host screen (extrachill#1143), a box to tick per name, and "Checked in"
 * for names already in. No emoji.
 *
 * @package ExtraChillEvents
 *
 * @var string  $print_title   Show title.
 * @var string  $print_when    Date and time line, or ''.
 * @var array[] $door_sections extrachill_events_door_list_sections() result.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$print_total = 0;
foreach ( $door_sections as $print_section ) {
	$print_total += count( $print_section['rows'] );
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>
<?php
/* translators: %s: show title. */
printf( esc_html__( 'Door list: %s', 'extrachill-events' ), esc_html( $print_title ) );
?>
</title>
</head>
<body>
<h1><?php echo esc_html( $print_title ); ?></h1>
<?php if ( '' !== $print_when ) : ?>
	<p><strong><?php echo esc_html( $print_when ); ?></strong></p>
<?php endif; ?>
<p>
<?php
printf(
	/* translators: %d: names on the door list. */
	esc_html( _n( '%d name on the door list. Tick the box as each person comes in.', '%d names on the door list. Tick the box as each person comes in.', $print_total, 'extrachill-events' ) ),
	(int) $print_total
);
?>
</p>
<?php if ( ! $door_sections ) : ?>
	<p><?php esc_html_e( 'No one is on the list yet.', 'extrachill-events' ); ?></p>
<?php endif; ?>
<?php foreach ( $door_sections as $print_section ) : ?>
	<h2>
	<?php
	printf(
		/* translators: 1: list name, 2: names on it. */
		esc_html__( '%1$s (%2$d)', 'extrachill-events' ),
		esc_html( extrachill_events_door_section_title( $print_section ) ),
		count( $print_section['rows'] )
	);
	?>
	</h2>
	<table border="1" cellpadding="6" cellspacing="0" width="100%">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'In', 'extrachill-events' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Name', 'extrachill-events' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Notes', 'extrachill-events' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $print_section['rows'] as $print_row ) : ?>
				<tr>
					<td><?php echo ! empty( $print_row['checked_in'] ) ? esc_html__( 'Checked in', 'extrachill-events' ) : '[&nbsp;&nbsp;]'; ?></td>
					<td><?php echo esc_html( '' !== (string) ( $print_row['name'] ?? '' ) ? (string) $print_row['name'] : (string) ( $print_row['guest_name'] ?? '' ) ); ?></td>
					<td>
					<?php
					if ( '' !== (string) ( $print_row['added_by'] ?? '' ) ) {
						/* translators: %s: name of the host who added the guest. */
						printf( esc_html__( 'Added by %s', 'extrachill-events' ), esc_html( (string) $print_row['added_by'] ) );
					}
					?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endforeach; ?>
</body>
</html>
