<?php
/**
 * Founder's Covenant (issue #701): a quiet About section on the Help screen.
 *
 * The covenant is the founder's personal declaration. It is bundled with the plugin, shown as written, never
 * loaded from a remote address, never asked to be accepted and never tied to a feature, plan or upsell. Its wording
 * is kept exact (and so is not run through translation); tests/unit/founder-covenant-test.php fails if it drifts.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class TZSEM_Founder_Covenant {

	const VERSION  = '1';
	const APPROVED = '2026-12-25';
	const ANCHOR   = 'tzsem-help-about';

	/** The covenant as approved, one paragraph per entry, exact wording. */
	public static function lines() {
		return array(
			'I declare not that I know the answers to existence, but that I have chosen how I shall seek them.',
			'I will pursue truth without extinguishing hope.',
			'I will embrace discovery without surrendering discernment.',
			'I will use my knowledge and abilities to expand opportunity rather than restrict it.',
			'I will seek prosperity without allowing wealth to determine my purpose.',
			'I will welcome collective wisdom without surrendering individual sovereignty.',
			'I will recognise myself as equally deserving of the humanity, freedom and compassion I wish for others.',
			'I will remain open to becoming more than I presently understand myself to be.',
			'My success shall ultimately be measured not by the magnitude of my achievements, but by the integrity with which I have lived.',
			'This is my commitment to my existence.',
		);
	}

	/** Prints the About section. Plain text and headings only: no form, no button, no outside link but the support address. */
	public static function render( $support_url ) {
		$heading_id = self::ANCHOR . '-covenant';
		?>
		<section id="<?php echo esc_attr( self::ANCHOR ); ?>" class="tzsem-help-about" aria-labelledby="<?php echo esc_attr( self::ANCHOR . '-title' ); ?>">
			<h2 id="<?php echo esc_attr( self::ANCHOR . '-title' ); ?>"><?php esc_html_e( 'About', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
			<p><?php esc_html_e( 'Scheduling & Enquiries Manager is built by Titan Zero. The products are guided by shared principles: truth, humanity, hope, individual sovereignty, collective participation, accessibility, and financial and operational sustainability, with purpose ahead of profit maximisation. Every free feature works on this site alone, without an account, payment or AI.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
			<h3 id="<?php echo esc_attr( $heading_id ); ?>"><?php esc_html_e( 'Founder\'s Covenant', 'titan-zero-scheduling-enquiries-manager' ); ?></h3>
			<p class="description">
				<?php
				printf(
					/* translators: 1: version number, 2: date the covenant was approved (YYYY-MM-DD). */
					esc_html__( 'A personal declaration by the founder of Titan Zero (version %1$s, %2$s). It is shared as written. It is not terms of use, and nobody using this plugin is asked to agree with it.', 'titan-zero-scheduling-enquiries-manager' ),
					esc_html( self::VERSION ),
					esc_html( self::APPROVED )
				);
				?>
			</p>
			<blockquote class="tzsem-founder-covenant" lang="en">
				<?php foreach ( self::lines() as $line ) : ?>
					<p><?php echo esc_html( $line ); ?></p>
				<?php endforeach; ?>
			</blockquote>
			<p class="description">
				<?php esc_html_e( 'To report an error in this text, or to suggest a change to the shared principles, email', 'titan-zero-scheduling-enquiries-manager' ); ?>
				<a href="<?php echo esc_url( $support_url ); ?>"><?php echo esc_html( str_replace( 'mailto:', '', (string) $support_url ) ); ?></a>.
			</p>
		</section>
		<?php
	}
}
