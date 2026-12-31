<?php
/**
 * The founder's covenant (issue #701): a personal declaration by the founder of Titan Zero, shown in the About section
 * at the end of the Help screen. It is bundled here, so it shows without any network call, and it is not translated,
 * because the wording must stay exactly as approved. Nothing asks anyone to agree to it, and using the plugin does not
 * mean endorsing it. It holds no personal details.
 *
 * @package TZSEMScheduling
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class TZSEM_Founder_Covenant {
    /** Version of the wording, from issue #701 (25 December 2026). Change it only with a new approved wording. */
    const VERSION = '1 (25 December 2026)';

    /** The approved wording, one paragraph per line, exactly as written. Not translated. */
    const LINES = array(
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

    /** The whole text, paragraphs separated by a blank line, for checks and plain-text use. */
    public static function text() {
        return implode( "\n\n", self::LINES );
    }

    /**
     * Prints the About section. $support_url is the Help screen's own support address, used as the way to report a
     * mistake in the text. The section holds no form, field or button that records anything.
     */
    public static function render( $support_url ) {
        ?>
        <h2 id="tzsem-help-about"><?php esc_html_e( 'About', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
        <div class="tzsem-help-section tzsem-help-about">
            <details class="tzsem-help-item tzsem-founder-covenant">
                <summary><?php esc_html_e( "Founder's covenant", 'titan-zero-scheduling-enquiries-manager' ); ?></summary>
                <div class="tzsem-help-answer">
                    <p class="description"><?php esc_html_e( 'A personal declaration by the founder of Titan Zero. It is not part of any agreement, nothing here asks you to accept it, and using this plugin does not mean you endorse it.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                    <blockquote lang="en">
                        <?php foreach ( self::LINES as $line ) : ?>
                            <p><?php echo esc_html( $line ); ?></p>
                        <?php endforeach; ?>
                    </blockquote>
                    <p class="description">
                        <?php
                        /* translators: %s: version and date of the wording */
                        echo esc_html( sprintf( __( 'Founder of Titan Zero. Version %s.', 'titan-zero-scheduling-enquiries-manager' ), self::VERSION ) );
                        ?>
                        <?php esc_html_e( 'This personal declaration is separate from how the product is run.', 'titan-zero-scheduling-enquiries-manager' ); ?>
                        <a href="<?php echo esc_url( $support_url ); ?>"><?php esc_html_e( 'Report a mistake in this text', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
                    </p>
                </div>
            </details>
        </div>
        <?php
    }
}
