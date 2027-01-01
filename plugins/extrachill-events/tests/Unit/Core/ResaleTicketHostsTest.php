<?php
/** Tests for Events Bot's resale host matching. */

use ExtraChillEvents\Abilities\ResaleTicketHosts;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/Abilities/ResaleTicketHosts.php';

/** @covers \ExtraChillEvents\Abilities\ResaleTicketHosts */
final class ResaleTicketHostsTest extends TestCase {
	public function test_resale_hosts_and_subdomains_match(): void {
		foreach ( array( 'ticketsmarter.com', 'stubhub.com', 'vividseats.com', 'tickpick.com', 'viagogo.com', 'gametime.co', 'ticketnetwork.com', 'megaseats.com', 'ticketcity.com', 'ticketliquidator.com', 'eventticketscenter.com' ) as $host ) {
			$this->assertSame( $host, ResaleTicketHosts::match( 'https://' . $host . '/show' ) );
		}
		$this->assertSame( 'shows.stubhub.com', ResaleTicketHosts::match( 'https://Shows.StubHub.com.:443/show' ) );
	}

	public function test_missing_links_lookalikes_and_official_sellers_do_not_match(): void {
		foreach ( array( '', 'https://notstubhub.com/show', 'https://stubhub.com.example.test/show', 'https://example.test/stubhub.com', 'https://seatgeek.com/show', 'https://ticketmaster.com/show', 'https://axs.com/show' ) as $url ) {
			$this->assertNull( ResaleTicketHosts::match( $url ) );
		}
	}

	public function test_site_can_replace_the_default_host_list(): void {
		$filter = static fn() => array( 'resale.example.test' );
		add_filter( 'extrachill_events_resale_ticket_hosts', $filter );
		try {
			$this->assertNull( ResaleTicketHosts::match( 'https://stubhub.com/show' ) );
			$this->assertSame( 'shows.resale.example.test', ResaleTicketHosts::match( 'https://shows.resale.example.test/show' ) );
		} finally {
			remove_filter( 'extrachill_events_resale_ticket_hosts', $filter );
		}
	}
}
