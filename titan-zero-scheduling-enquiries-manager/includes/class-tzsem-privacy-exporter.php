<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
/**
 * WordPress personal-data export and erase support for the plugin's own tables that hold personal data: bookings,
 * website enquiries and their triage notes, local customers, missed-call and text-reply records, queued reminders and
 * customer emails, booking-assistant chats from earlier versions, and client-portal sign-in records. Customer, quote and
 * payment records belong to Scheduling & Enquiries Manager, Quotes and Invoicing (19 Oct split).
 *
 * Coverage is listed in email_tables(). Every table that holds personal data is either listed there or is documented
 * in no_personal_data_tables() with the reason it holds none.
 *
 * @package TZSEMScheduling
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-tzsem-stored-data.php';
require_once __DIR__ . '/class-tzsem-tables.php';
require_once __DIR__ . '/class-tzsem-contact-rules.php';


/** Export and erase the personal data this plugin stores, matched by an exact email address (and by phone numbers recorded against it). */
class TZSEM_Privacy_Exporter {
	const PAGE_SIZE   = 50;
	const ERASE_BATCH = 100;
	/** Plugin-owned tables outside the TZSEM_Tables list, named as their owning classes name them. */
	const LOCAL_CUSTOMERS = 'tzsem_local_customers';
	const LOCAL_SERVICES  = 'tzsem_local_services';
	const EVENT_OUTBOX    = 'tzsem_customer_event_outbox';

	/** Register the exporter, the eraser and the suggested privacy policy text. */
	public static function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'add_policy_content' ) );
	}

	/** Add the suggested text for the site's privacy policy page. */
	public static function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Scheduling & Enquiries Manager', 'titan-zero-scheduling-enquiries-manager' ),
			wp_kses_post( self::policy_text() )
		);
	}

	/** Suggested privacy policy text. Describes what the plugin stores and each outside service it can contact. */
	private static function policy_text() {
		$sections = array(
			array(
				__( 'Bookings and booking forms', 'titan-zero-scheduling-enquiries-manager' ),
				__( 'Each booking or form submission stores what the customer entered, such as name, email address, phone number, address, booking date and time, and the answers to the form fields. While the setting "Store user\'s IP address?" is on (it is on by default), the IP address of the request is stored with the booking too. The activity log records booking changes with the booking number, the time and the logged-in user who made the change. Booking records are kept until you delete them in Scheduling & Enquiries Manager. If a customer explicitly joins the waitlist for a released booking, that record also stores their consent, the offered time and expiry, withdrawal or accepted booking reference. An offer does not reserve a slot or send an email. Calendar invitation files that contain booking details are saved in your uploads folder and are normally deleted once the email is sent.', 'titan-zero-scheduling-enquiries-manager' ),
			),
			array(
				__( 'Guided booking and the change-or-cancel assistant', 'titan-zero-scheduling-enquiries-manager' ),
				__( 'If guided booking is turned on (it is off by default), the words a visitor types are used on your site to find a matching service and to show the free times. Before anything is saved, the visitor sees a summary and presses Confirm. Their name, contact details and notes are then stored with the booking, as they are for the standard booking form. The change-or-cancel assistant only explains the steps, such as using the link in the booking email or asking staff for help. It does not change a booking, it stores nothing, and it does not send the visitor\'s message to any outside service.', 'titan-zero-scheduling-enquiries-manager' ),
			),
			array(
				__( 'Customer photos', 'titan-zero-scheduling-enquiries-manager' ),
				__( 'If a booking or quote form has a photo field, the photos a customer adds (JPEG, PNG or WebP, up to 5 MB each) are saved only when a private non-webroot directory has been configured by the administrator. They are not sent to Titan Zero by the quote request contract. Staff can review quote requests manually; local photos remain private. Staff who can manage bookings open them from the booking list. Photos can include details such as the place they were taken, which the file itself records. The export tool includes verified photo bytes as Base64 text, and reports an error if the private receipt is unavailable. The erase tool retains booking identity when photo cleanup cannot be verified.', 'titan-zero-scheduling-enquiries-manager' ),
			),
			array(
				__( 'Enquiries, customers and staff contacts', 'titan-zero-scheduling-enquiries-manager' ),
				__( 'Website enquiries store the name, email address, phone number, preferred contact method and enquiry text. Enquiry triage stores the intent, urgency and spam assessment for each enquiry, a draft quote, and a hashed IP address. Local customer records store the name, email address, phone number, address and notes you enter. The staff contact list stores the name, phone number and email address of each staff member you add. These records are kept until you delete them in Scheduling & Enquiries Manager.', 'titan-zero-scheduling-enquiries-manager' ),
			),
			array(
				__( 'Client portal', 'titan-zero-scheduling-enquiries-manager' ),
				__( 'When a client asks for a sign-in link, their email address is stored in a short-lived local database record with the one-time link for 20 minutes and with their session for 2 hours. A cookie named tz_sem_portal_session holds the session token; only its hash is stored in the database. After these times the records stop working, and the plugin removes them during routine cleanup. Sign-in links and sessions issued by older versions must be requested again; any old cache-only records expire in their original time windows.', 'titan-zero-scheduling-enquiries-manager' ),
			),
			array(
				__( 'Missed-call texts, text replies and reminders', 'titan-zero-scheduling-enquiries-manager' ),
				__( 'If missed-call texts are turned on, the caller\'s phone number is sent to the SMS gateway you set up. The site counts texts per number for 24 hours, under a hashed key, to limit how many are sent. The missed-call log keeps only the last four digits. The callback and reply records keep the caller\'s full phone number, and the text-conversation records keep only a hashed key, turn count and opt-out flag. When a caller replies STOP, UNSUBSCRIBE, END, CANCEL or QUIT, the full number is added to an opt-out list kept in your WordPress options, and no more texts are sent until the caller replies START. The reminder and customer-email queues refer to bookings by number and hold the customer email address for messages that have not yet been sent. If a webhook is turned on, each booking event sends the booking details to the address you enter.', 'titan-zero-scheduling-enquiries-manager' ),
			),
			array(
				__( 'Captcha', 'titan-zero-scheduling-enquiries-manager' ),
				__( 'The captcha sets a cookie named rand_code and a temporary record. Both expire after 30 minutes.', 'titan-zero-scheduling-enquiries-manager' ),
			),
			array(
				__( 'Exporting and erasing', 'titan-zero-scheduling-enquiries-manager' ),
				__( 'The WordPress export tool includes the bookings, enquiries, enquiry triage notes, local customer records, callback and reply records, queued reminders and customer emails, and booking-assistant chats from earlier versions that match the email address requested. Records that are matched by phone number are found through the phone numbers saved against that address. The WordPress erase tool deletes these matching records, the client-portal sign-in links and sessions for that address, and the booking records that match it. Deleted records cannot be recovered. The phone-number opt-out list is kept as a WordPress option and is not matched by email address, so it is neither exported nor erased. Staff contacts are not deleted by the erase tool.', 'titan-zero-scheduling-enquiries-manager' ),
			),
			array(
				__( 'Deleting the plugin', 'titan-zero-scheduling-enquiries-manager' ),
				__( 'Deleting the plugin does not delete bookings or settings unless you add define( \'TZ_DELETE_DATA_ON_UNINSTALL\', true ); to wp-config.php before you delete it. Chat photos and calendar invitation files are removed when the plugin is deleted.', 'titan-zero-scheduling-enquiries-manager' ),
			),
		);

		// Outside services: the same list as the readme's External services section.
		$services = array(
			array(
				__( 'An SMS gateway you choose, and your phone system. When a call is missed, the caller\'s phone number and one text message with the booking link are sent to the gateway address you enter. The plugin does not include a gateway or phone provider, so check that provider\'s terms and privacy policy before you turn this on.', 'titan-zero-scheduling-enquiries-manager' ),
				array(),
			),
			array(
				__( 'A web page you name in the setup wizard for service import. The site makes one ordinary request for that page and reads its list items once. No customer data is sent. The page owner\'s terms and privacy policy apply.', 'titan-zero-scheduling-enquiries-manager' ),
				array(),
			),
			array(
				__( 'A webhook endpoint you enter. Each booking created or booking status update sends a signed message with the booking details. If the endpoint does not accept it, the plugin retries, making up to 5 attempts in total. The receiving service\'s terms and privacy policy apply.', 'titan-zero-scheduling-enquiries-manager' ),
				array(),
			),
			array(
				__( 'Titan Zero account pairing (titanzero.pro), only when an administrator explicitly submits a pairing code. This technical exchange sends the site ID, a one-time value and the code before separate hosted AI data consent. Plan checks send the site ID and a one-time value using the site key as a Bearer credential; replies must be signed. Only verified paid capabilities are checked hourly; a Free site checks only on explicit pairing or Check plan now. No customer or booking data is sent. Pairing validity defaults to 365 days (configurable from one hour to 400 days). Expired pairing cannot authorize requests, but saved pairing details and site key remain until disconnected, replaced or a reported revocation clears them.', 'titan-zero-scheduling-enquiries-manager' ),
				array( 'Titan Zero' => 'https://titanzero.io/privacy/' ),
			),
			array(
				__( 'Titan Zero hosted AI (titanzero.pro), only after the site is paired and an administrator ticks the types of data it may receive. Standalone Free does not use this service. The request types below describe optional connector capabilities, not activation of the paid service. It receives a visitor\'s question and its language when the question is not covered by your own approved answers and the answer fallback is on; the question text of your approved answers and unmatched visitor questions when FAQ search is allowed, to build search vectors kept on this site; enquiry and call totals for a month when an administrator asks for monthly insights; and, on a paid plan, the general instructions an administrator types on the Assistant and Agent Teams screen. The plugin screens text for common email address, web address and phone number patterns. This screening may miss identifying details, so do not enter personal or customer information in hosted AI prompts. This hosted AI connector does not send customer records. The hosted service chooses the AI model provider that processes the question; the plugin does not contact a model provider itself. The site keeps a log of each request\'s feature, result and time, never its content, for 30 days by default (1 to 365 days can be set). Revoke consent or disconnect in Intelligence to stop hosted AI. A signed pairing revocation from Titan Zero clears the connection and pairing.', 'titan-zero-scheduling-enquiries-manager' ),
				array( 'Titan Zero' => 'https://titanzero.io/privacy/' ),
			),
			array(
				__( 'Titan Zero connected booking (titanzero.pro), only for a form an administrator explicitly maps through Connected booking setup (or legacy wp-config.php) on a paired site with a separate connected-booking grant. Signed catalogue requests send site identity; availability requests send calendar and service identifiers and requested dates. Neither sends customer records. When a visitor books on a mapped form, their name, email address and/or phone number when supplied, service and booking time are sent to Titan Zero, which keeps the booking; this site keeps no booking record for that form. For browser recovery, the tab stores only a random token. WordPress retains the encrypted original request in a non-autoloaded option, recoverable for 30 minutes. Deletion is scheduled at expiry, with later cleanup if cron is delayed. If confirmation was lost, use the same tab to recover the original booking. Missing or expired recovery does not imply failure; contact the business before another request.', 'titan-zero-scheduling-enquiries-manager' ),
				array( 'Titan Zero' => 'https://titanzero.io/privacy/' ),
			),
			array(
				__( 'Titan Zero hosted service contract, only if an administrator separately stores a contract key and the data areas it may read. Pairing, AI consent or plan alone do not authorize this access. Signed requests from the hosted service can then read the services, locations, booking times and statuses (without customer names or contact details), booking counts, form field names and a few settings of this site. Requests to change bookings are refused.', 'titan-zero-scheduling-enquiries-manager' ),
				array( 'Titan Zero' => 'https://titanzero.io/privacy/' ),
			),
			array(
				__( 'Titan Zero quote request sharing is not available. Website enquiries, customer contact details, booking answers and private customer photos are not sent through the quote request contract. Staff can handle quote requests locally. Manual quotes may take longer.', 'titan-zero-scheduling-enquiries-manager' ),
				array( 'Titan Zero' => 'https://titanzero.io/privacy/' ),
			),
			array(
				__( 'WhatsApp and SMS buttons below the booking form. These are links, not a connection: when a visitor taps one, their own phone or browser opens WhatsApp or their messaging app. The site does not contact WhatsApp.', 'titan-zero-scheduling-enquiries-manager' ),
				array( 'WhatsApp' => 'https://www.whatsapp.com/legal/privacy-policy' ),
			),
		);

		$html = '<p>' . esc_html__( 'Scheduling & Enquiries Manager stores the personal data below in your WordPress database. It does not create an account, collect a licence key or report usage to its author. It works on its own: nothing is sent to the plugin author unless an administrator pairs the site with a Titan Zero account, as described under Outside services.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		foreach ( $sections as $section ) {
			$html .= '<h4>' . esc_html( $section[0] ) . '</h4><p>' . esc_html( $section[1] ) . '</p>';
		}
		$html .= '<h4>' . esc_html__( 'Outside services', 'titan-zero-scheduling-enquiries-manager' ) . '</h4>';
		$html .= '<p>' . esc_html__( 'These services are used only when you turn them on and enter their details. The plugin does not load scripts, fonts or images from outside services on public pages.', 'titan-zero-scheduling-enquiries-manager' ) . '</p><ul>';
		foreach ( $services as $service ) {
			$html .= '<li>' . esc_html( $service[0] );
			$links = array();
			foreach ( $service[1] as $name => $url ) {
				$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			}
			if ( array() !== $links ) {
				$html .= ' ' . esc_html__( 'Privacy policy:', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . implode( ', ', $links ) . '.';
			}
			$html .= '</li>';
		}
		$html .= '</ul>';
		return $html;
	}

	/** Add this eraser to the WordPress privacy tools registry.
	 *
	 * @param array $erasers Existing erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['tzsem-bookings'] = array(
			'eraser_friendly_name' => __( 'Scheduling & Enquiries Manager records', 'titan-zero-scheduling-enquiries-manager' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Plugin-owned tables that hold personal data for the requested address. Each entry:
	 * - label:  name shown in exports and erase messages.
	 * - table:  table name without the WordPress prefix.
	 * - where:  function( $email, $identity ) returning array( SQL with %i/%s placeholders, values ). Used for both export and erase.
	 * - fields: column => export label. Empty values are skipped.
	 * - extra:  optional function( $row ) returning more export items.
	 *
	 * Order matters for erase: enquiry triage is listed before the enquiries it refers to.
	 *
	 * @return array
	 */
	private static function email_tables() {
		return array(
			'enquiry_triage'        => array(
				'label'  => __( 'Enquiry triage notes', 'titan-zero-scheduling-enquiries-manager' ),
				'table'  => TZSEM_Tables::ENQUIRY_TRIAGE,
				'where'  => function ( $email ) {
					global $wpdb;
					return array( 'enquiry_id IN (SELECT id FROM %i WHERE LOWER(email) = %s)', array( $wpdb->prefix . TZSEM_Tables::ENQUIRIES, $email ) );
				},
				'fields' => array(
					'primary_intent' => __( 'Main intent', 'titan-zero-scheduling-enquiries-manager' ),
					'intents'        => __( 'Intents', 'titan-zero-scheduling-enquiries-manager' ),
					'urgency'        => __( 'Urgency', 'titan-zero-scheduling-enquiries-manager' ),
					'spam_state'     => __( 'Spam check', 'titan-zero-scheduling-enquiries-manager' ),
					'route'          => __( 'Route', 'titan-zero-scheduling-enquiries-manager' ),
					'quote_draft'    => __( 'Draft quote', 'titan-zero-scheduling-enquiries-manager' ),
					'created'        => __( 'Created', 'titan-zero-scheduling-enquiries-manager' ),
				),
			),
			'enquiries'             => array(
				'label'  => __( 'Website enquiries', 'titan-zero-scheduling-enquiries-manager' ),
				'table'  => TZSEM_Tables::ENQUIRIES,
				'where'  => function ( $email ) {
					return array( 'LOWER(email) = %s', array( $email ) );
				},
				'fields' => array(
					'name'              => __( 'Name', 'titan-zero-scheduling-enquiries-manager' ),
					'email'             => __( 'Email address', 'titan-zero-scheduling-enquiries-manager' ),
					'phone'             => __( 'Phone number', 'titan-zero-scheduling-enquiries-manager' ),
					'preferred_contact' => __( 'Preferred contact', 'titan-zero-scheduling-enquiries-manager' ),
					'enquiry'           => __( 'Enquiry', 'titan-zero-scheduling-enquiries-manager' ),
					'source'            => __( 'Source', 'titan-zero-scheduling-enquiries-manager' ),
					'status'            => __( 'Status', 'titan-zero-scheduling-enquiries-manager' ),
					'received_utc'      => __( 'Received (UTC)', 'titan-zero-scheduling-enquiries-manager' ),
				),
			),
			'local_customers'       => array(
				'label'  => __( 'Local customer records', 'titan-zero-scheduling-enquiries-manager' ),
				'table'  => self::LOCAL_CUSTOMERS,
				'where'  => function ( $email ) {
					return array( 'LOWER(email) = %s', array( $email ) );
				},
				'fields' => array(
					'name'       => __( 'Name', 'titan-zero-scheduling-enquiries-manager' ),
					'email'      => __( 'Email address', 'titan-zero-scheduling-enquiries-manager' ),
					'phone'      => __( 'Phone number', 'titan-zero-scheduling-enquiries-manager' ),
					'address'    => __( 'Address', 'titan-zero-scheduling-enquiries-manager' ),
					'notes'      => __( 'Notes', 'titan-zero-scheduling-enquiries-manager' ),
					'created_at' => __( 'Created (UTC)', 'titan-zero-scheduling-enquiries-manager' ),
				),
			),
			'missed_call_actions'   => array(
				'label'  => __( 'Missed-call callbacks and text replies', 'titan-zero-scheduling-enquiries-manager' ),
				'table'  => TZSEM_Tables::CONTACT_ACTIONS,
				'where'  => function ( $email, $identity ) {
					return self::in_clause( 'phone', $identity['phones'] );
				},
				'fields' => array(
					'kind'         => __( 'Type', 'titan-zero-scheduling-enquiries-manager' ),
					'source'       => __( 'Source', 'titan-zero-scheduling-enquiries-manager' ),
					'phone'        => __( 'Phone number', 'titan-zero-scheduling-enquiries-manager' ),
					'match_status' => __( 'Customer match', 'titan-zero-scheduling-enquiries-manager' ),
					'reason'       => __( 'Reason', 'titan-zero-scheduling-enquiries-manager' ),
					'state'        => __( 'State', 'titan-zero-scheduling-enquiries-manager' ),
					'created_at'   => __( 'Created (UTC)', 'titan-zero-scheduling-enquiries-manager' ),
				),
			),
			'sms_conversations'     => array(
				'label'  => __( 'Text-message conversations', 'titan-zero-scheduling-enquiries-manager' ),
				'table'  => TZSEM_Tables::SMS_CONVERSATIONS,
				'where'  => function ( $email, $identity ) {
					return self::in_clause( 'conversation_key', $identity['keys'] );
				},
				'fields' => array(
					'turns'         => __( 'Automated replies sent', 'titan-zero-scheduling-enquiries-manager' ),
					'opted_out'     => __( 'Opted out of texts', 'titan-zero-scheduling-enquiries-manager' ),
					'window_started' => __( 'Conversation started (UTC)', 'titan-zero-scheduling-enquiries-manager' ),
					'updated_at'    => __( 'Updated (UTC)', 'titan-zero-scheduling-enquiries-manager' ),
				),
			),
			'reminder_outbox'       => array(
				'label'  => __( 'Queued booking reminders', 'titan-zero-scheduling-enquiries-manager' ),
				'table'  => TZSEM_Tables::BOOKING_ACTIONS,
				'where'  => function ( $email ) {
					global $wpdb;
					return array( 'booking_id IN (SELECT id FROM %i WHERE LOWER(notifyto) = %s)', array( $wpdb->prefix . TZSEM_Tables::BOOKINGS, $email ) );
				},
				'fields' => array(
					'booking_id'   => __( 'Booking record', 'titan-zero-scheduling-enquiries-manager' ),
					'action_type'  => __( 'Action', 'titan-zero-scheduling-enquiries-manager' ),
					'state'        => __( 'State', 'titan-zero-scheduling-enquiries-manager' ),
					'available_at' => __( 'Due (UTC)', 'titan-zero-scheduling-enquiries-manager' ),
				),
			),
			'customer_event_outbox' => array(
				'label'  => __( 'Queued customer emails', 'titan-zero-scheduling-enquiries-manager' ),
				'table'  => self::EVENT_OUTBOX,
				'where'  => function ( $email ) {
					global $wpdb;
					return array(
						'(booking_id IN (SELECT id FROM %i WHERE LOWER(notifyto) = %s) OR LOWER(payload) LIKE %s)',
						array( $wpdb->prefix . TZSEM_Tables::BOOKINGS, $email, '%"to":"' . $wpdb->esc_like( $email ) . '"%' ),
					);
				},
				'fields' => array(
					'booking_id'   => __( 'Booking record', 'titan-zero-scheduling-enquiries-manager' ),
					'event_type'   => __( 'Email type', 'titan-zero-scheduling-enquiries-manager' ),
					'state'        => __( 'State', 'titan-zero-scheduling-enquiries-manager' ),
					'available_at' => __( 'Due (UTC)', 'titan-zero-scheduling-enquiries-manager' ),
				),
				'extra'  => function ( $row ) {
					$payload = json_decode( (string) $row->payload, true );
					if ( ! is_array( $payload ) ) {
						return array();
					}
					$items = array();
					foreach ( array( 'to' => __( 'Sent to', 'titan-zero-scheduling-enquiries-manager' ), 'subject' => __( 'Subject', 'titan-zero-scheduling-enquiries-manager' ), 'body' => __( 'Message', 'titan-zero-scheduling-enquiries-manager' ) ) as $name => $label ) {
						if ( isset( $payload[ $name ] ) && is_string( $payload[ $name ] ) && '' !== $payload[ $name ] ) {
							$items[] = array( 'name' => $label, 'value' => self::plain_text( $payload[ $name ] ) );
						}
					}
					return $items;
				},
			),
		);
	}

	/**
	 * Plugin tables that were checked and hold no personal data, with the reason. A table listed here is not exported
	 * or erased. Tests fail if a table in this list gains a contact column.
	 *
	 * @return array table name => reason
	 */
	public static function no_personal_data_tables() {
		return array(
			self::LOCAL_SERVICES => 'Service catalogue only: name, description, price, duration, GST flag and archived flag. No column identifies a person.',
		);
	}

	/** Add this exporter to the WordPress privacy tools registry.
	 *
	 * @param array $exporters Existing exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['tzsem-bookings'] = array(
			'exporter_friendly_name' => __( 'Scheduling & Enquiries Manager bookings', 'titan-zero-scheduling-enquiries-manager' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		if ( class_exists( 'TZSEM_Booking_Uploads' ) ) {
			$exporters['tzsem-booking-photos'] = array(
				'exporter_friendly_name' => __( 'Scheduling & Enquiries Manager photo files', 'titan-zero-scheduling-enquiries-manager' ),
				'callback' => array( __CLASS__, 'export_photos' ),
			);
		}
		foreach ( self::email_tables() as $tzsem_key => $tzsem_table ) {
			$exporters[ 'tzsem-' . $tzsem_key ] = array(
				'exporter_friendly_name' => $tzsem_table['label'],
				'callback'               => function ( $email_address, $page = 1 ) use ( $tzsem_key ) {
					return self::export_table( $tzsem_key, $email_address, $page );
				},
			);
		}
		return $exporters;
	}

	/** Export one bounded page of an email-keyed or phone-keyed table for an exact email address.
	 *
	 * @param string $key           Key from email_tables().
	 * @param string $email_address Email address supplied by WordPress privacy tools.
	 * @param int    $page          One-based page number.
	 * @return array|WP_Error
	 */
	private static function export_table( $key, $email_address, $page ) {
		global $wpdb;
		$tables = self::email_tables();
		if ( ! isset( $tables[ $key ] ) || ! is_string( $email_address ) ) {
			return array( 'data' => array(), 'done' => true );
		}
		$config        = $tables[ $key ];
		$email_address = strtolower( trim( $email_address ) );
		if ( '' === $email_address || ! is_email( $email_address ) || sanitize_email( $email_address ) !== $email_address ) {
			return array( 'data' => array(), 'done' => true );
		}
		$max_page = intdiv( PHP_INT_MAX, self::PAGE_SIZE );
		if ( ( ! is_int( $page ) && ! is_string( $page ) ) ||
			false === filter_var( $page, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => $max_page ) ) ) ) {
			return new WP_Error( 'tzsem_invalid_export_page', __( 'Invalid booking export page.', 'titan-zero-scheduling-enquiries-manager' ) );
		}
		$page = (int) $page;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! is_string( $wpdb->prefix ) || '' === $wpdb->prefix ) {
			return self::storage_error();
		}

		$table = $wpdb->prefix . $config['table'];
		$ready = self::table_state( $table );
		if ( null === $ready ) {
			return self::storage_error();
		}
		// A table that is not installed holds no records for this address.
		if ( ! $ready ) {
			return array( 'data' => array(), 'done' => true );
		}
		$identity = self::identity( $email_address );
		if ( false === $identity ) {
			return self::storage_error();
		}
		list( $sql, $values ) = call_user_func( $config['where'], $email_address, $identity );
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the WHERE fragment adds its own placeholders at run time; the count is checked where the fragment is built.
			$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the WHERE fragment is built from fixed column clauses in the table config; every value is a placeholder.
				'SELECT * FROM %i WHERE ' . $sql . ' ORDER BY id ASC LIMIT %d OFFSET %d',
				...array_merge( array( $table ), $values, array( self::PAGE_SIZE + 1, ( $page - 1 ) * self::PAGE_SIZE ) )
			)
		);
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return self::storage_error();
		}

		$has_more = count( $rows ) > self::PAGE_SIZE;
		$data     = array();
		foreach ( array_slice( $rows, 0, self::PAGE_SIZE ) as $row ) {
			$items = array();
			foreach ( $config['fields'] as $column => $label ) {
				if ( ! isset( $row->$column ) || '' === (string) $row->$column ) {
					continue;
				}
				$items[] = array( 'name' => $label, 'value' => self::plain_text( $row->$column ) );
			}
			if ( isset( $config['extra'] ) ) {
				$items = array_merge( $items, call_user_func( $config['extra'], $row ) );
			}
			if ( array() === $items ) {
				continue;
			}
			$data[] = array(
				'group_id'    => 'tzsem-' . $key,
				'group_label' => $config['label'],
				'item_id'     => $key . '-' . absint( isset( $row->id ) ? $row->id : 0 ),
				'data'        => $items,
			);
		}
		return array( 'data' => $data, 'done' => ! $has_more );
	}

	/**
	 * Erase the plugin's personal data for an exact email address.
	 *
	 * Booking records are deleted in batches, with their queued reminders and customer emails in the same batch.
	 * WordPress calls again while done is false. Once every booking is gone, the other tables listed in
	 * email_tables() are cleared for the address, then the client-portal sign-in records.
	 *
	 * @param string $email_address Email address supplied by WordPress privacy tools.
	 * @param int    $page          One-based page number.
	 * @return array
	 */
	public static function erase( $email_address, $page = 1 ) {
		global $wpdb;
		$response = array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );

		// Same identity rule as export: invalid input matches nothing.
		if ( ! is_string( $email_address ) || ! is_int( $page ) || $page < 1 ) {
			return $response;
		}
		$email_address = strtolower( trim( $email_address ) );
		if ( '' === $email_address || ! is_email( $email_address ) || sanitize_email( $email_address ) !== $email_address ) {
			return $response;
		}
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix, $wpdb->options ) || ! is_string( $wpdb->prefix ) || '' === $wpdb->prefix ) {
			return self::erase_unavailable();
		}

		// Phone numbers are read before any row is removed, because some tables are matched through them.
		$identity = self::identity( $email_address );
		if ( false === $identity ) {
			return self::erase_unavailable();
		}

		$removed = array();
		$table   = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
		$state   = self::table_state( $table );
		if ( null === $state ) {
			return self::erase_unavailable();
		}
		if ( $state ) {
			$ids = $wpdb->get_col( $wpdb->prepare(
				'SELECT id FROM %i WHERE LOWER(notifyto) = %s ORDER BY id ASC LIMIT %d',
				$table,
				$email_address,
				self::ERASE_BATCH + 1
			) );
			if ( ! is_array( $ids ) || ! empty( $wpdb->last_error ) ) {
				return self::erase_unavailable();
			}
			$has_more = count( $ids ) > self::ERASE_BATCH;
			$batch    = array_map( 'absint', array_slice( $ids, 0, self::ERASE_BATCH ) );
			if ( array() !== $batch ) {
				$dependents = self::delete_booking_dependents( $batch );
				if ( false === $dependents ) {
					return self::erase_unavailable( $removed );
				}
				$removed = self::add_counts( $removed, $dependents );
			}
			foreach ( $batch as $booking_id ) {
				if ( class_exists( 'TZSEM_Booking_Uploads' ) ) {
					$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, posted_data FROM %i WHERE id=%d AND LOWER(notifyto)=%s', $table, $booking_id, $email_address ) );
					$booking = is_object( $row ) ? self::decode_booking( $row->posted_data ) : null;
					if ( ! empty( $wpdb->last_error ) || ! TZSEM_Booking_Uploads::erase_receipt( $booking_id, $booking ) ) {
						return self::erase_unavailable( $removed );
					}
				}
				$wpdb->last_error = '';
				$deleted = $wpdb->delete( $table, array( 'id' => $booking_id ), array( '%d' ) );
				if ( 1 !== $deleted || ! empty( $wpdb->last_error ) ) {
					// Report what was removed and ask WordPress to retry; the rest of the batch is left in place.
					return self::erase_unavailable( $removed );
				}
				$removed['bookings'] = isset( $removed['bookings'] ) ? $removed['bookings'] + 1 : 1;
				do_action( 'tzsem_item_deleted', $booking_id );
			}
			$response['done'] = ! $has_more;
		}
		if ( ! $response['done'] ) {
			return self::erase_response( $removed, false );
		}

		// Every booking for this address is gone. Clear the other tables, in the order listed in email_tables().
		foreach ( self::email_tables() as $key => $config ) {
			$table_name = $wpdb->prefix . $config['table'];
			$state      = self::table_state( $table_name );
			if ( null === $state ) {
				return self::erase_unavailable( $removed );
			}
			if ( ! $state ) {
				continue;
			}
			list( $sql, $values ) = call_user_func( $config['where'], $email_address, $identity );
			$wpdb->last_error     = '';
			$count                = $wpdb->query( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the WHERE fragment is built from fixed column clauses in the table config; every value is a placeholder.
				'DELETE FROM %i WHERE ' . $sql,
				...array_merge( array( $table_name ), $values )
			) );
			if ( false === $count || ! empty( $wpdb->last_error ) ) {
				return self::erase_unavailable( $removed );
			}
			$removed[ $key ] = (int) $count;
		}

		// Client-portal sign-in links and sessions store a serialized array whose 'email' entry is the address. Their keys are hashed,
		// so candidates are found by the quoted address inside the serialized text, then each one is decoded and compared exactly.
		$portal = 0;
		if ( class_exists( 'TZSEM_Portal_Identity_Store' ) ) {
			$portal = TZSEM_Portal_Identity_Store::erase_for( $email_address );
			if ( false === $portal ) { return self::erase_unavailable( $removed ); }
		}
		// Legacy database transients are not authoritative anymore. Remove their exact rows
		// directly even when WordPress is using an external object cache.
		foreach ( array( 'tz_sem_portal_link_', 'tz_sem_portal_session_' ) as $prefix ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND (LOWER(option_value) LIKE %s OR LOWER(option_value) = %s)",
				$wpdb->options,
				$wpdb->esc_like( '_transient_' . $prefix ) . '%',
				'%' . $wpdb->esc_like( '"' . $email_address . '"' ) . '%',
				$email_address
			) );
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
				return self::erase_unavailable( $removed );
			}
			foreach ( $rows as $row ) {
				$raw = isset( $row->option_value ) && is_string( $row->option_value ) ? $row->option_value : '';
				$identity_row = TZSEM_Stored_Data::decode( $raw );
				// Very old portal sessions held the email string itself. They cannot authenticate,
				// but their exact persisted address is still subject to erasure.
				$legacy_email = null !== $identity_row && isset( $identity_row['email'] ) && is_string( $identity_row['email'] ) ? $identity_row['email'] : $raw;
				if ( strtolower( trim( $legacy_email ) ) !== $email_address ) { continue; }
				$name = (string) $row->option_name;
				$transient = substr( $name, strlen( '_transient_' ) );
				$timeout = '_transient_timeout_' . $transient;
				$gone = $wpdb->delete( $wpdb->options, array( 'option_name' => $name ), array( '%s' ) );
				if ( false === $gone || ! empty( $wpdb->last_error ) ) { return self::erase_unavailable( $removed ); }
				if ( false === $wpdb->delete( $wpdb->options, array( 'option_name' => $timeout ), array( '%s' ) ) || ! empty( $wpdb->last_error ) ) { return self::erase_unavailable( $removed ); }
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $transient, 'transient' );
					wp_cache_delete( $name, 'options' );
					wp_cache_delete( $timeout, 'options' );
				}
				$portal += (int) $gone;
			}
		}
		if ( $portal > 0 ) {
			$removed['portal'] = $portal;
		}
		return self::erase_response( $removed, true );
	}

	/**
	 * Delete the queued reminders and customer emails for one batch of bookings, before the bookings themselves go.
	 *
	 * @param int[] $booking_ids Booking ids in this batch.
	 * @return array|false Counts by table key, or false when a delete fails.
	 */
	private static function delete_booking_dependents( array $booking_ids ) {
		global $wpdb;
		$counts       = array();
		$placeholders = implode( ', ', array_fill( 0, count( $booking_ids ), '%d' ) );
		foreach ( array( 'reminder_outbox' => TZSEM_Tables::BOOKING_ACTIONS, 'customer_event_outbox' => self::EVENT_OUTBOX ) as $key => $bare ) {
			$table = $wpdb->prefix . $bare;
			$state = self::table_state( $table );
			if ( null === $state ) {
				return false;
			}
			if ( ! $state ) {
				continue;
			}
			$wpdb->last_error = '';
			$count            = $wpdb->query( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders are generated from a count of integer ids; every value is a placeholder.
				'DELETE FROM %i WHERE booking_id IN (' . $placeholders . ')',
				...array_merge( array( $table ), $booking_ids )
			) );
			if ( false === $count || ! empty( $wpdb->last_error ) ) {
				return false;
			}
			$counts[ $key ] = (int) $count;
		}
		return $counts;
	}

	/** Build the erase response from counts keyed by table, in the same order as the export. */
	private static function erase_response( array $removed, $done ) {
		$response = array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => (bool) $done );
		$labels   = self::erase_labels();
		foreach ( $removed as $key => $count ) {
			if ( $count < 1 || ! isset( $labels[ $key ] ) ) {
				continue;
			}
			$response['items_removed'] = true;
			/* translators: 1: record group name, 2: number of records deleted. */
			$response['messages'][] = sprintf( _n( '%1$s: %2$d record deleted.', '%1$s: %2$d records deleted.', $count, 'titan-zero-scheduling-enquiries-manager' ), $labels[ $key ], $count );
		}
		return $response;
	}

	/** Group names used in erase messages, by count key. */
	private static function erase_labels() {
		$labels = array(
			'bookings' => __( 'Booking records', 'titan-zero-scheduling-enquiries-manager' ),
			'portal'   => __( 'Client-portal sign-in records', 'titan-zero-scheduling-enquiries-manager' ),
		);
		foreach ( self::email_tables() as $key => $config ) {
			$labels[ $key ] = $config['label'];
		}
		return $labels;
	}

	/** Add two sets of counts by key. */
	private static function add_counts( array $total, array $more ) {
		foreach ( $more as $key => $count ) {
			$total[ $key ] = ( isset( $total[ $key ] ) ? $total[ $key ] : 0 ) + (int) $count;
		}
		return $total;
	}

	/**
	 * Phone numbers and conversation keys recorded against an address. Read from the enquiry and local customer
	 * records; keys are the hashes the text-message tables store for each of those numbers.
	 *
	 * @param string $email Lower-cased, validated email address.
	 * @return array{phones: string[], keys: string[]}|false
	 */
	private static function identity( $email ) {
		global $wpdb;
		$phones = array();
		foreach ( array( $wpdb->prefix . TZSEM_Tables::ENQUIRIES, $wpdb->prefix . self::LOCAL_CUSTOMERS ) as $table ) {
			$state = self::table_state( $table );
			if ( null === $state ) {
				return false;
			}
			if ( ! $state ) {
				continue;
			}
			$raw = $wpdb->get_col( $wpdb->prepare( 'SELECT phone FROM %i WHERE LOWER(email) = %s', $table, $email ) );
			if ( ! is_array( $raw ) || ! empty( $wpdb->last_error ) ) {
				return false;
			}
			foreach ( $raw as $value ) {
				$e164 = TZSEM_Contact_Rules::normalise_e164( (string) $value );
				if ( '' !== $e164 ) {
					$phones[ $e164 ] = true;
				}
			}
		}
		$phones = array_keys( $phones );

		$keys      = array();
		$sms_table = $wpdb->prefix . TZSEM_Tables::SMS_CONVERSATIONS;
		if ( array() !== $phones ) {
			$state = self::table_state( $sms_table );
			if ( null === $state ) {
				return false;
			}
			if ( $state ) {
				$companies = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT company_id FROM %i', $sms_table ) );
				if ( ! is_array( $companies ) || ! empty( $wpdb->last_error ) ) {
					return false;
				}
				foreach ( $companies as $company_id ) {
					foreach ( $phones as $e164 ) {
						$keys[] = TZSEM_Contact_Rules::conversation_key( (int) $company_id, $e164 );
					}
				}
			}
		}
		return array( 'phones' => $phones, 'keys' => $keys );
	}

	/** Build an IN clause for a list of values. An empty list matches nothing. */
	private static function in_clause( $column, array $values ) {
		if ( array() === $values ) {
			return array( '1 = 0', array() );
		}
		return array( $column . ' IN (' . implode( ', ', array_fill( 0, count( $values ), '%s' ) ) . ')', array_values( $values ) );
	}

	/**
	 * Whether a table exists.
	 *
	 * @return bool|null true or false, or null when the check itself failed.
	 */
	private static function table_state( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found            = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( ! empty( $wpdb->last_error ) ) {
			return null;
		}
		return $table === $found;
	}

	/** Export one bounded page of booking records for an exact email address.
	 *
	 * @param string $email_address Email address supplied by WordPress privacy tools.
	 * @param int    $page          One-based page number.
	 * @return array|WP_Error
	 */
	/** One exact file per export page; never accumulate a whole customer's photo library in memory. */
	public static function export_photos( $email_address, $page = 1 ) {
		global $wpdb;
		if ( ! is_string( $email_address ) ) { return array( 'data' => array(), 'done' => true ); }
		$email_address = strtolower( trim( $email_address ) );
		if ( '' === $email_address || ! is_email( $email_address ) || sanitize_email( $email_address ) !== $email_address ) { return array( 'data' => array(), 'done' => true ); }
		if ( ( ! is_int( $page ) && ! is_string( $page ) ) || false === filter_var( $page, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) ) { return self::storage_error(); }
		if ( ! class_exists( 'TZSEM_Booking_Uploads' ) || ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $wpdb->prefix ) ) { return self::storage_error(); }
		$remaining = (int) $page - 1;
		$table = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
		$after = 0;
		while ( true ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, posted_data FROM %i WHERE LOWER(notifyto)=%s AND id>%d ORDER BY id ASC LIMIT 50', $table, $email_address, $after ) );
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { return self::storage_error(); }
			foreach ( $rows as $row ) {
				$after = (int) $row->id;
				$booking = self::decode_booking( $row->posted_data );
				if ( null === $booking ) { return self::storage_error(); }
				$receipt_refs = TZSEM_Booking_Uploads::receipt_refs( $booking );
				if ( false === $receipt_refs ) { return self::storage_error(); }
				foreach ( $receipt_refs as $list ) {
					foreach ( $list as $ref ) {
						if ( $remaining > 0 ) { --$remaining; continue; }
						$path = TZSEM_Booking_Uploads::receipt_path( $after, $booking, $ref );
						if ( '' === $path ) { return self::storage_error(); }
						$bytes = file_get_contents( $path, false, null, 0, TZSEM_Booking_Uploads::MAX_BYTES + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bounded, scoped local file, never URL.
						if ( ! is_string( $bytes ) || strlen( $bytes ) !== $ref['size'] || ! hash_equals( $ref['sha256'], hash( 'sha256', $bytes ) ) ) { return self::storage_error(); }
						return array( 'data' => array( array(
							'group_id' => 'tzsem-booking-photos', 'group_label' => __( 'Booking photo files', 'titan-zero-scheduling-enquiries-manager' ),
							'item_id' => 'photo-' . $after . '-' . $ref['id'],
							'data' => array(
								array( 'name' => __( 'Filename', 'titan-zero-scheduling-enquiries-manager' ), 'value' => sanitize_text_field( $ref['name'] ) ),
								array( 'name' => __( 'MIME type', 'titan-zero-scheduling-enquiries-manager' ), 'value' => $ref['mime'] ),
								array( 'name' => 'SHA-256', 'value' => $ref['sha256'] ),
								array( 'name' => __( 'File bytes (Base64)', 'titan-zero-scheduling-enquiries-manager' ), 'value' => base64_encode( $bytes ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary-to-text privacy export, not executable.
							),
						) ), 'done' => false );
					}
				}
			}
			if ( count( $rows ) < 50 ) { return array( 'data' => array(), 'done' => true ); }
		}
	}

	public static function export( $email_address, $page = 1 ) {
		global $wpdb;

		// Validate identity before sanitizing: stripping characters must never
		// turn an invalid input into a different customer's valid address.
		if ( ! is_string( $email_address ) ) { return array( 'data' => array(), 'done' => true ); }
		$email_address = strtolower( trim( $email_address ) );
		if ( '' === $email_address || ! is_email( $email_address ) || sanitize_email( $email_address ) !== $email_address ) {
			return array( 'data' => array(), 'done' => true );
		}
		$max_page = intdiv( PHP_INT_MAX, self::PAGE_SIZE );
		if ( ( ! is_int( $page ) && ! is_string( $page ) ) ||
			false === filter_var( $page, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => $max_page ) ) ) ) {
			return new WP_Error( 'tzsem_invalid_export_page', __( 'Invalid booking export page.', 'titan-zero-scheduling-enquiries-manager' ) );
		}
		$page = (int) $page;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ||
			! method_exists( $wpdb, 'get_row' ) || ! isset( $wpdb->prefix ) || ! is_string( $wpdb->prefix ) || '' === $wpdb->prefix ) {
			return self::storage_error();
		}

		$table  = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
		$tzsem_offset = ( $page - 1 ) * self::PAGE_SIZE;
		// Validate this fixed WordPress table identifier before placing it in SQL.
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $table ) ) {
			return self::storage_error();
		}
		$tzsem_local_rows = $wpdb->get_results(
			$wpdb->prepare("SELECT id, formid, time, notifyto, ipaddr, posted_data FROM %i WHERE LOWER(notifyto) = %s ORDER BY id ASC LIMIT %d OFFSET %d", $table, $email_address, self::PAGE_SIZE + 1, $tzsem_offset)
		);
		if ( ! is_array( $tzsem_local_rows ) || ! empty( $wpdb->last_error ) ) {
			return self::storage_error();
		}

		$has_more = count( $tzsem_local_rows ) > self::PAGE_SIZE;
		$tzsem_local_rows     = array_slice( $tzsem_local_rows, 0, self::PAGE_SIZE );
		$forms    = array();
		$tzsem_data     = array();
		foreach ( $tzsem_local_rows as $row ) {
			$booking = self::decode_booking( isset( $row->posted_data ) ? $row->posted_data : null );
			if ( null === $booking ) {
				continue;
			}

			$form_id = isset( $row->formid ) ? absint( $row->formid ) : 0;
			if ( ! array_key_exists( $form_id, $forms ) ) {
				$forms[ $form_id ] = self::get_form( $form_id );
			}
			$tzsem_local_form = $forms[ $form_id ];
			if ( $tzsem_local_form instanceof WP_Error ) { return $tzsem_local_form; }
			if ( null === $tzsem_local_form ) {
				// The calendar form is missing or unreadable: the booking's own stored fields are still this person's data.
				$tzsem_local_form = array( 'name' => __( 'Booking form no longer available', 'titan-zero-scheduling-enquiries-manager' ), 'fields' => array() );
				foreach ( array_keys( $booking ) as $tzsem_key ) {
					$tzsem_local_form['fields'][ $tzsem_key ] = sanitize_text_field( (string) $tzsem_key );
				}
			}

			unset( $tzsem_local_form['fields']['tzsem_upload_stage'], $tzsem_local_form['fields']['tzsem_uploads'], $tzsem_local_form['fields']['tzsem_local_waitlist_v1'] );
			$fields = self::submitted_fields( $booking, $tzsem_local_form['fields'] );
            // Waitlist metadata is kept within the original booking, so existing booking erasure removes it.
            // Export the person's data, not the internal signature/configuration hash.
            $waitlist = $booking['tzsem_local_waitlist_v1'] ?? null;
            if ( is_array( $waitlist ) ) {
                $labels = array(
                    'state' => __( 'Waitlist state', 'titan-zero-scheduling-enquiries-manager' ),
                    'joined_at' => __( 'Waitlist consent time (UTC timestamp)', 'titan-zero-scheduling-enquiries-manager' ),
                    'consent_version' => __( 'Waitlist consent version', 'titan-zero-scheduling-enquiries-manager' ),
                    'offered_at' => __( 'Waitlist offer time (UTC timestamp)', 'titan-zero-scheduling-enquiries-manager' ),
                    'date' => __( 'Waitlist offered date', 'titan-zero-scheduling-enquiries-manager' ),
                    'slot' => __( 'Waitlist offered slot', 'titan-zero-scheduling-enquiries-manager' ),
                    'expires_at' => __( 'Waitlist expiry (UTC timestamp)', 'titan-zero-scheduling-enquiries-manager' ),
                    'withdrawn_at' => __( 'Waitlist withdrawal time (UTC timestamp)', 'titan-zero-scheduling-enquiries-manager' ),
                    'accepted_at' => __( 'Waitlist acceptance time (UTC timestamp)', 'titan-zero-scheduling-enquiries-manager' ),
                    'accepted_id' => __( 'Waitlist new booking reference', 'titan-zero-scheduling-enquiries-manager' ),
                );
                foreach ( $labels as $key => $label ) {
                    if ( isset( $waitlist[$key] ) && is_scalar( $waitlist[$key] ) ) { $fields[] = array( 'name'=>$label, 'value'=>self::plain_text( (string)$waitlist[$key] ) ); }
                }
            }

			if ( class_exists( 'TZSEM_Booking_Uploads' ) ) {
				$fields = array_merge( $fields, TZSEM_Booking_Uploads::export_items( $booking ) );
			}
			$ip_address = isset( $row->ipaddr ) ? self::plain_text( $row->ipaddr ) : '';
			if ( '' !== $ip_address ) {
				$fields[] = array( 'name' => __( 'IP address', 'titan-zero-scheduling-enquiries-manager' ), 'value' => $ip_address );
			}
			$tzsem_data[] = array(
				'group_id'    => 'tzsem-bookings',
				'group_label' => __( 'Scheduling & Enquiries Manager bookings', 'titan-zero-scheduling-enquiries-manager' ),
				'item_id'     => 'booking-' . absint( isset( $row->id ) ? $row->id : 0 ),
				'data'        => array_merge(
					array(
						array( 'name' => __( 'Booking record', 'titan-zero-scheduling-enquiries-manager' ), 'value' => absint( isset( $row->id ) ? $row->id : 0 ) ),
						array( 'name' => __( 'Submitted', 'titan-zero-scheduling-enquiries-manager' ), 'value' => self::plain_text( isset( $row->time ) ? $row->time : '' ) ),
						array( 'name' => __( 'Booking form', 'titan-zero-scheduling-enquiries-manager' ), 'value' => $tzsem_local_form['name'] ),
					),
					$fields
				),
			);
		}

		return array( 'data' => $tzsem_data, 'done' => ! $has_more );
	}

	/** Decode only array/scalar legacy payloads; never restore PHP objects. */
	private static function decode_booking( $serialized ) {
		if ( ! is_string( $serialized ) || '' === $serialized ) {
			return null;
		}
		$booking = TZSEM_Stored_Data::decode($serialized);
		if ( ! is_array( $booking ) || ! self::is_safe_value( $booking ) ) {
			return null;
		}
		return $booking;
	}

	/** Reject incomplete-class objects, resources and excessive nesting. */
	private static function is_safe_value( $tzsem_value, $depth = 0 ) {
		if ( $depth > 16 ) {
			return false;
		}
		if ( is_array( $tzsem_value ) ) {
			foreach ( $tzsem_value as $tzsem_key => $child ) {
				if ( ! is_int( $tzsem_key ) && ! is_string( $tzsem_key ) ) {
					return false;
				}
				if ( ! self::is_safe_value( $child, $depth + 1 ) ) {
					return false;
				}
			}
			return true;
		}
		return is_scalar( $tzsem_value ) || null === $tzsem_value;
	}

	/** Load one form's labels and field names from the legacy form table. */
	private static function get_form( $form_id ) {
		global $wpdb;
		if ( ! $form_id ) {
			return null;
		}
		$table = $wpdb->prefix . TZSEM_Tables::FORMS;
		$row   = $wpdb->get_row( $wpdb->prepare("SELECT form_name, form_structure FROM %i WHERE id = %d", $table, $form_id) );
		if ( ! empty( $wpdb->last_error ) ) { return self::storage_error(); }
		if ( ! is_object( $row ) || ! isset( $row->form_structure ) ) {
			return null;
		}

		$structure = json_decode( str_replace( '&qquot;', '"', (string) $row->form_structure ), true );
		if ( ! is_array( $structure ) || empty( $structure[0] ) || ! is_array( $structure[0] ) ) {
			return null;
		}
		$fields = array();
		foreach ( $structure[0] as $field ) {
			if ( ! is_array( $field ) || empty( $field['name'] ) || empty( $field['title'] ) || ! is_string( $field['name'] ) || ! is_string( $field['title'] ) ) {
				continue;
			}
			$type = isset( $field['ftype'] ) && is_string( $field['ftype'] ) ? strtolower( $field['ftype'] ) : '';
			if ( in_array( $type, array( 'fhidden', 'fpassword', 'fcaptcha', 'fhtml', 'fsection', 'fbutton', 'fsubmit' ), true ) ) {
				continue;
			}
			$fields[ $field['name'] ] = sanitize_text_field( $field['title'] );
		}
		if ( empty( $fields ) ) {
			return null;
		}
		return array(
			'name'   => self::plain_text( isset( $row->form_name ) ? $row->form_name : '' ),
			'fields' => $fields,
		);
	}

	/** Return only configured customer form fields, excluding internal metadata. */
	private static function submitted_fields( $booking, $field_labels ) {
		$tzsem_data = array();
		foreach ( $field_labels as $field_name => $tzsem_label ) {
			if ( ! array_key_exists( $field_name, $booking ) || ! self::is_safe_value( $booking[ $field_name ] ) ) {
				continue;
			}
			$tzsem_value = self::export_value( $booking[ $field_name ] );
			if ( null === $tzsem_value || '' === $tzsem_value || array() === $tzsem_value ) {
				continue;
			}
			// WordPress' HTML export formatter expects a string, not an array.
			// JSON preserves nested checkbox values without flattening them away.
			if ( is_array( $tzsem_value ) ) {
				$tzsem_value = wp_json_encode( $tzsem_value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
				if ( false === $tzsem_value ) { $tzsem_value = ''; }
			}
			$tzsem_data[] = array( 'name' => $tzsem_label, 'value' => $tzsem_value );
		}
		return $tzsem_data;
	}

	/** Normalize submitted values for the WordPress privacy exporter format. */
	private static function export_value( $tzsem_value ) {
		if ( is_array( $tzsem_value ) ) {
			$values = array();
			foreach ( $tzsem_value as $tzsem_key => $child ) {
				$values[ $tzsem_key ] = self::export_value( $child );
			}
			return $values;
		}
		return is_scalar( $tzsem_value ) ? self::plain_text( $tzsem_value ) : null;
	}

	private static function storage_error() {
		return new WP_Error( 'tzsem_export_unavailable', __( 'Booking export data is temporarily unavailable. Please retry.', 'titan-zero-scheduling-enquiries-manager' ) );
	}

	/** Erase failed part-way: report what was removed, keep the rest, and ask for a retry. */
	private static function erase_unavailable( array $removed = array() ) {
		$response = self::erase_response( $removed, true );
		$response['items_retained'] = true;
		$response['messages'][]     = __( 'Scheduling & Enquiries Manager records could not be checked. Please retry.', 'titan-zero-scheduling-enquiries-manager' );
		return $response;
	}

	private static function plain_text( $tzsem_value ) {
		return sanitize_text_field( is_scalar( $tzsem_value ) ? (string) $tzsem_value : '' );
	}
}
