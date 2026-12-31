<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-help.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
if ( ! is_admin() ) { echo esc_html__( 'Direct access not allowed.', 'titan-zero-scheduling-enquiries-manager' ); exit; }

// Support goes to the titanzero.io support page for this plugin.
$tzsem_help_support_url = 'mailto:support@titanzero.io';
wp_enqueue_script( 'tzsem-adminb-help', plugins_url( 'js/inline/adminb-help.js', __FILE__ ), array(), '2.0.1', true );

$tzsem_help_sections = array(

    array(
        'id'    => 'start',
        'title' => __( 'Getting started', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'What does Scheduling & Enquiries Manager do?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'It takes appointments and bookings for services that have set schedules, durations and capacity. You define calendars, services and working hours, customers book through a form on your site, and you manage every booking from the WordPress admin.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I set it up?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'On Dashboard, choose Start setup. Smart setup guides business details, calendars and booking confirmation. Enter real services and prices, then publish a booking page explicitly. Optional detailed presets are separate, under Settings, then Preset Setup.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Do I need to write any code?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'No. Settings, Addons and the setup wizards cover everything for a normal site. The Developers section describes optional hooks for people who extend the plugin.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can I test it without taking real bookings?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes. Open your booking page in a private browser window, make a test booking, then check that it appears in Booking Orders and that the confirmation email arrives. Use Block Times to close the test date afterwards if needed.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Where is the Scheduling & Enquiries Manager menu?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Scheduling & Enquiries Manager is in the main WordPress admin menu. Depending on your permissions, it includes Dashboard, Bookings, Calendar, Enquiries, Customers, Services, Pipeline, Workers, Equipment & rooms, Locations, Forms & portal, Intelligence, Booking report, Add-ons and Settings. Settings holds the other tools as tabs. Booking Orders, Schedule and Stats open from each calendar.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'calendars',
        'title' => __( 'Calendars and services', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'What is a calendar?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'A calendar is one bookable schedule with its own services, working hours, booking form and settings. Run several, for example one per team member, location or type of work.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Where do I create a calendar?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Go to Calendar, then Manage calendars, then New Calendar. Give it a name, set its services and working hours, and save it.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Where do I see all my bookings?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Calendar shows every booking from every calendar. Switch between Day, Week and Month, and filter to one calendar with the Calendar box. Each booking links to its calendar’s Booking Orders. Cancelled bookings stay visible, marked by their status.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can a service have an address?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes. Open Services and choose Address beside a service. Enter where it is given and, optionally, pick one of your saved locations. The address is saved for your records. It is kept apart from the calendar, so editing the calendar does not remove it. Renaming a service starts its address again.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I put the booking form on a page?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Open the calendar’s Publish section and copy the shortcode labelled Shortcode for Pages and Posts. It looks like <code>[TZSEM_SCHEDULING id="5"]</code>, where 5 is the calendar’s ID. Paste it into a page, a post or a shortcode block. The Publish wizard can also insert the form into a new or existing page or post for you.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can I hide a calendar from the schedule view?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes. On the Calendar display tab in Settings, open Advanced and tick Hide this calendar from the schedule.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is the difference between admin and website titles?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'The Calendar display tab has two versions of the event title and details: one for the admin area and one for your website. Keep internal notes out of the website version.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can staff see blocked times in the admin calendar?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes, if Show blocked times in the admin calendar is ticked under Advanced on the Calendar display tab.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is Scheduling Preview?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'It is a read-only planner for administrators under Scheduling & Enquiries Manager. It previews daily, weekly or monthly visits against the calendar’s rules, recorded occupancy, capacity and service buffers. It does not create bookings or send messages.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What are Workers, and what is the availability preview?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Workers is for the people, equipment and rooms bookings use. Locations, a tab of Workers & locations, hold the places where they work: each location has a name, address, phone, timezone and the postcodes it covers. Each worker has a name, role, type, location, phone, email, notes, working days and hours, days off, how many bookings they take at once, and any time needed before or after each booking. Each location has a name, address, phone, timezone and the postcodes it covers. The availability preview checks who could take a booking. It does not book anything.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I offer more than one place for a service?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'If a service has capacity, such as a group class, the form shows a Quantity field so the customer can book more than one place. The label can be changed in the form’s text settings. Scheduling rules check capacity and overlaps when a booking is made, and again when it is confirmed.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I block some places on a multi-place service?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'On Block Times, set the Quantity to the number of places you want closed. Leave it at 1 for a single place.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do time zones work?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Times use the WordPress site timezone, so set it under Settings, then General in WordPress. Opening hours, closed dates, booking limits, daylight-saving changes, capacity and blocks are all checked again when a booking is confirmed.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'bookings',
        'title' => __( 'Bookings and staff', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'Where do I see bookings?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Each calendar has Booking Orders, which lists its bookings. Schedule shows them on a calendar view, and Stats shows totals. Reports includes the full statistics view.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What do the booking statuses mean?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Each appointment has one status: Approved (the default), Pending, Cancelled, Cancelled by customer, Rejected or Attended. Change it in Booking Orders. Pending bookings can be cancelled automatically if you turn on Automatically cancel pending bookings.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I add a booking by hand?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Open the calendar and choose Add Booking. Use this for phone calls and walk-in customers.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I close a day or a time?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Use Block Times on the calendar to stop customers booking specific dates or times, for example public holidays or staff leave.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can I see the next appointments on my dashboard?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes. Turn on Dashboard Widget: Upcoming appointments under Addons. It shows the next appointments on the WordPress dashboard.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can I export bookings to a spreadsheet?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes. Export booking or schedule data as CSV. On the CSV export tab in Settings, list any fields you want left out of each export.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Where can I see what happened and who changed it?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Activity Logs shows recorded activity. Switch it on from the Add-ons screen. Only administrators can clear the log, using the Clear log button.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can a staff member see messages sent to customers?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Administrators choose who can open the messages list, using the Users with access to the messages list setting.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can customers send a request instead of booking straight away?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes. Each calendar can be set to Instant or Request. A request is saved as Pending, and it still takes up the places it asks for. The customer gets a Booking request received email that says it is not a confirmation. Choose the default in Settings, then Other settings, under Booking intake, or choose it in the Preset Setup wizard. You can change each calendar there too.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I approve or decline a request?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Open the booking in Booking Orders and change each appointment’s status. Choose Approved to accept it, or a cancelled or rejected status to decline it. If only some appointments in a request are approved, the customer receives a Booking request status update listing each appointment’s status.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Do bookings I add by hand skip the captcha?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes. Bookings added from the admin area skip the captcha, so you can add phone and walk-in bookings.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'rules',
        'title' => __( 'Booking rules and add-ons', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'How do I limit appointments per customer?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Turn on Limit the number of appointments per user under Addons and set the maximum in its settings.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I require a password to book?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Turn on Password for making bookings under Addons and set the password. Customers must enter it before they can submit a booking. Share it only with customers who should book. The password is stored as a one-way hash, so it cannot be read back. To change it, enter a new one.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What do reminders do?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Reminder notifications send an email before the appointment. The timing is set in hours before the appointment, and you can write the subject and message yourself on the Addons page.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What do follow-ups do?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'FollowUp notifications send an email after the booking ends. The timing is set in hours after the end, with its own subject and message.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What does “Automatically cancel pending bookings” do?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'It cancels bookings that are still pending after the number of hours you set in its settings, so unconfirmed time slots become free again.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is Email Blacklist for?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'It refuses public bookings made with listed email addresses or domains. Enter one entry per line: a full address, a domain, or @domain. The list applies to the whole site, and you can set the message the customer sees when a booking is refused.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Why is availability cached?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Cache Booking Availability keeps a copy of the availability display for busy sites. The cache is cleared when bookings change, so customers still see current times.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do customers choose single days?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Turn on Single Days Selection Interface under Addons, then on each booking form turn on the alternative time slot selection interface. For that form you can set how many days and how many slots show first, the CSS class for the calendar, the date format, and the text for more slots.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Does the booking form have a captcha?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes. Each booking form has a Use Captcha Verification setting, which is on by default. The captcha needs the PHP GD image library on your server. If GD is not installed, the captcha is not shown. Bookings you add from the admin area never show it.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'messaging',
        'title' => __( 'Emails, messages and integrations', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'Do the SMS and WhatsApp buttons send messages?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'No. They add a button that lets visitors open a chat with you on SMS or WhatsApp. They do not send messages to customers in bulk.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do automatic email reports work?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'On the Email reports tab, turn on Send reports automatically. Choose how many days between reports, the hour to send them, the sender address and the recipient addresses. Set the subject and message, and choose plain text or HTML. The CSV file is attached automatically. The hour uses the server’s time.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Why are some messages still waiting?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Queued messages are sent by WordPress scheduled tasks. They are sent when those tasks run, so on a quiet site they can wait for the next visitor. See Troubleshooting for how to run them on a timer.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How does the WebHook add-on work?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'It sends booking events to a secure URL you control. The events are booking.created and booking.status_update_attempted. Each request is a JSON body with the headers X-TZFD-Event (the event name), X-TZFD-Event-ID, X-TZFD-Timestamp, Idempotency-Key (the same value as the event ID) and X-TZFD-Signature. Failed deliveries are retried after 1, 5, 15 and 60 minutes.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I check the webhook signature?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'The signature header has the form <code>sha256=</code> followed by the HMAC-SHA256 of the raw request body, using the secret you set in WebHook settings. Compute it on the exact body you received, not on re-encoded JSON, and compare the two values. Accept the event only when they match.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is Missed-Call Text-Back?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Existing enabled legacy integrations only. They accept missed-call events from your phone system and text callers a booking link through your own SMS gateway. New activation or re-enabling is not offered. Manage the saved settings in Add-ons; the phone system signs requests using the generated secret. Nothing is accepted until a secret is set.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I see bookings in my phone or calendar app?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Turn on iCal Export under Addons. Each calendar gets a feed link. Subscribe to it in Google Calendar, Outlook or Apple Calendar, and the bookings will update there.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can I send an email report for one form only?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes. Edit that form’s settings and use the report settings there. The Email reports tab in Settings covers all forms.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'packs',
        'title' => __( 'Vertical packs', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'What are vertical packs?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Packs are ready-made presets for a vertical, with usual services and reference answers. Install one from Vertical Packs, then review the services and answers it adds and change any you do not want. You can also upload your own pack as a JSON file of up to 512 KB.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Why do I see a notice about booking availability?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Administrators see reminders on Scheduling & Enquiries Manager screens. The availability reminder suggests turning on Cache Booking Availability under Add-ons. Choose Remind me in 30 days to hide a reminder for a month. Only administrators see them.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'access',
        'title' => __( 'Access and permissions', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'Who can open the Scheduling & Enquiries Manager menu?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Administrators and the Titan Zero Worker and Titan Zero Manager roles can open it. Editors cannot. Each person then sees only the calendars they have been given access to.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Who can change the settings?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Scheduling & Enquiries Manager screens are for Administrators and for the Titan Zero Worker and Titan Zero Manager WordPress roles. Editors and other roles have no Scheduling & Enquiries Manager access. Which screens each role may use is set in Scheduling & Enquiries Manager.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I let a staff member manage one calendar?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Open that calendar’s settings and turn on Allow selected users access also to the calendar settings. Then choose the users under Select users with access. Administrators always see every calendar.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'settings',
        'title' => __( 'Settings reference', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'What is on the Settings screen?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Settings is split into tabs: Email reports, Troubleshooting, CSV export, Calendar display, Other settings, Help, Status update emails, Scheduling Preview, Preset Setup and Vertical Packs. Each tab has its own save button, so save before you move to another tab.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What does Other settings control?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'It holds site-wide options. Turn on Block spam bots to add a hidden field that stops most spam bots from submitting the booking form. Admin language sets the language of the admin screens. Booking intake sets the default for calendars and whether each calendar is Instant or Request; only administrators can change it.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is the Troubleshooting tab for?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'It holds tools that check the bookings database table and apply any missing updates. Back up your database before you use them.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I change how the forms look?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Scheduling & Enquiries Manager has no custom CSS editor in this version. Add any CSS you need through your theme’s Additional CSS screen, then clear any page cache so visitors see the change.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What happens to my data if I uninstall?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'By default, your bookings and settings are kept. To delete all plugin data when the plugin is removed, add <code>define( \'TZ_DELETE_DATA_ON_UNINSTALL\', true );</code> to wp-config.php before you uninstall. This cannot be undone.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Where are the add-on settings?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'On the Add-ons page. Eligible add-ons have an on or off switch and their own settings. Legacy missed-call settings are available only while already enabled.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Which tabs can I reach from the Scheduling & Enquiries Manager menu?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Settings opens the settings tabs. Help, Status update emails, Scheduling Preview, Preset Setup and Vertical Packs are tabs there too, and open their own pages with the same tab bar.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I answer a personal data request?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Scheduling & Enquiries Manager adds its booking records to the WordPress personal data export, matched by the exact email address. Use Tools, then Export Personal Data in WordPress. To erase, use Tools, then Erase Personal Data: this deletes that address’s booking records automatically, and it cannot be undone.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'troubleshooting',
        'title' => __( 'Troubleshooting', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'The form shows, but no times appear.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Check that the calendar has working hours on those dates, that the dates are not blocked under Block Times, and that the slots are not already full.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Booking emails do not arrive.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Check that your site can send email. An SMTP plugin is the usual fix. Then check the sender address in the calendar’s email settings, and look in the customer’s spam folder.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Reminders, follow-ups or reports are late.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'WordPress runs scheduled tasks when someone visits the site. On a quiet site, set up a real server cron job that calls wp-cron.php regularly, for example every five minutes, and turn off WordPress’s own visit-triggered cron if your host supports it.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Times look wrong in emails or on the schedule.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'The site uses the timezone set in WordPress under Settings, then General. Set it there first. The email report hour uses the server’s time, so check that too.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'The shortcode shows as plain text.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Copy the shortcode from the calendar’s Publish section again, so the calendar number is right, and put it in a shortcode block or a shortcode field.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'My customer portal styles do not show.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Check that you clicked Save styles and create pages on the Customer Portal screen, clear your caching plugin’s cache, and test in a private browser window.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'A staff member sees the menu but no calendars.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'That is expected until the calendar’s user access setting includes them under Select users with access. Administrators always see every calendar.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'My existing enabled legacy Missed-Call add-on rejects every request.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Check three things: the request carries X-TZFD-Timestamp (Unix seconds, within five minutes of the server clock) and X-TZFD-Signature (sha256= followed by the HMAC-SHA256 of the timestamp, a dot, and the exact raw body, keyed with the secret), and the request is sent to the address ending in /wp-json/titan-zero-scheduling-enquiries-manager/v1/missed-call. A repeated signature is refused.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'The webhook signature does not match.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Use the raw request body, with no reformatting, and the same secret saved in WebHook settings. Remember the header value starts with sha256= before the hex signature.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'The page still shows old form content after a change.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Clear your caching plugin’s cache and any CDN cache, then test in a private browser window.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'The captcha does not appear on my form.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Check that Use Captcha Verification is on for that form, and that the server has the PHP GD extension. Without GD, the captcha is hidden.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'A request still shows as Pending.', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'That is expected until you change each appointment’s status in Booking Orders.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can a customer cancel or change their own booking?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Yes, if the calendar sends a confirmation to the customer. Set “Send confirmation/thank you message to user?” to Yes on the calendar. The customer’s email then links to a page where they can cancel the booking. A single-appointment booking can also be rescheduled from a link in that email. Both pages use a secure token that is sent only to the customer, so nobody else can change the booking. Check the result in Booking Orders.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'developers',
        'title' => __( 'Developers', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'Which shortcodes are available?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( '<code>[TZSEM_SCHEDULING id="N"]</code> shows a calendar’s booking form. <code>[TZSEM_SCHEDULING_LIST]</code> lists bookings for the calendar and date range you set.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Who can see the booking list shortcode?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Only administrators. Visitors see nothing where <code>[TZSEM_SCHEDULING_LIST]</code> is placed, because the list shows customer details. You can still set the fields attribute to leave out anything you do not want shown.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I change the total a customer pays?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Use the filter <code>tzsem_invoice_amount</code>. It receives the amount and an array with <code>formid</code> and <code>itemnumber</code>, and returns the new amount.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How do I clear the availability cache from code?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Run the action <code>tzsem_cache_clean</code> with the calendar’s form ID as its only argument.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What REST endpoints does the plugin expose?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( '<code>/wp-json/titan-zero-scheduling-enquiries-manager/v1/missed-call</code> receives events from your phone system and checks the signature on every request. Resource routes under <code>/wp-json/titan-zero-scheduling-enquiries-manager/v1/</code> need an administrator login.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What do webhook events contain?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Each event is a JSON body with a schema version of 1. Check the signature before you trust a request, and treat a repeated Event-ID as a duplicate you have already handled.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Which scheduled tasks does the plugin use?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Reminders, follow-ups, automatic cancellation, webhook delivery and the message outbox each run as a WordPress scheduled event. You can list them with <code>wp cron event list</code> if you have WP-CLI. Deactivating the plugin removes them.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Can I set the intake mode from code?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Settings is the easier route. From code, call <code>TZSEM_Intake_Mode::set_for_form( $form_id, \'request\' )</code>. It must run as a logged-in administrator. It returns true, or an error if the form does not exist or the mode is not valid. Use <code>instant</code> to switch back. The setting is stored per form in the option <code>tzsem_intake_mode_{id}</code>.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'How can another system read a booking’s status?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Send a GET request to <code>/wp-json/titan-zero-scheduling-enquiries-manager/v1/bookings/{id}</code>. It needs an administrator login and returns the status only. Customer and appointment details are left out on purpose.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Which actions send WebHook events?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'A new booking fires <code>tzsem_process_data</code>, which sends booking.created. A status change fires <code>tzsem_update_status</code>, which sends booking.status_update_attempted.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),

    array(
        'id'    => 'glossary',
        'title' => __( 'Glossary', 'titan-zero-scheduling-enquiries-manager' ),
        'items' => array(
            array( __( 'What is an add-on?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'An optional feature, such as Reminder notifications, that you switch on from the Addons page. Each one has its own settings.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is a service?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'Something a customer can book, such as a 60-minute consultation or a site visit. Each service has a duration, and it belongs to a calendar.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is a shortcode?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'A short code in square brackets, such as <code>[TZSEM_SCHEDULING id="5"]</code>, that WordPress replaces with a feature when the page is shown.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is a vertical pack?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'A preset for one vertical or business type. It contains usual services and reference answers that you can install and then adjust.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is a secret?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'A long password shared between your site and another system, used to check that a request really comes from that system. Use at least 32 random characters and do not share it in public.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is capacity?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'The number of places a service or time slot can hold, such as the seats in a class. Customers can book more than one place, up to the capacity, using the Quantity field.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'What is request mode?', 'titan-zero-scheduling-enquiries-manager' ),
                   __( 'A form setting where bookings arrive as requests for review, not as confirmed bookings. Requests show as Pending until you approve them.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),
);

$tzsem_help_guides = array(
    array( __( 'Before you go live', 'titan-zero-scheduling-enquiries-manager' ), array(
        __( 'Set your timezone in WordPress under Settings, then General.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Create the calendar, its services and working hours, and block any closed dates.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Publish the form on a page and copy its shortcode.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Make a test booking in a private browser window, then check Booking Orders and the confirmation email.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Turn on the add-ons you need: reminders, follow-ups and the email blacklist.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Set up a real cron job for scheduled tasks, if your site is quiet.', 'titan-zero-scheduling-enquiries-manager' ),
    ) ),
    array( __( 'Create your first calendar', 'titan-zero-scheduling-enquiries-manager' ), array(
        __( 'Go to Calendar, then Manage calendars, then New Calendar.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Give the calendar a name and set its services, durations and working hours.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Use Block Times for any closed dates.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Click Publish and copy the shortcode into a page.', 'titan-zero-scheduling-enquiries-manager' ),
    ) ),
    array( __( 'Block a holiday or a day off', 'titan-zero-scheduling-enquiries-manager' ), array(
        __( 'Open the calendar and choose Block Times.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Pick the date or the time range you want closed.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Check the booking form in a private window to confirm customers cannot pick that day.', 'titan-zero-scheduling-enquiries-manager' ),
    ) ),
    array( __( 'Turn on automatic email reports', 'titan-zero-scheduling-enquiries-manager' ), array(
        __( 'Go to Settings, then Email reports.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Turn on Send reports automatically and choose how often and at what hour.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Enter the sender address and the recipient addresses.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Save the report settings. The report is sent at the hour you chose.', 'titan-zero-scheduling-enquiries-manager' ),
    ) ),
    array( __( 'Install an industry pack', 'titan-zero-scheduling-enquiries-manager' ), array(
        __( 'Go to Vertical Packs and find your vertical.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Install it, then review the services and answers it adds.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Change or remove anything that does not fit your business.', 'titan-zero-scheduling-enquiries-manager' ),
    ) ),
    array( __( 'Verify webhook events on your side', 'titan-zero-scheduling-enquiries-manager' ), array(
        __( 'Switch WebHook on from the Add-ons screen, then enter your receiving URL and a secret of at least 32 characters.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'On your side, compute HMAC-SHA256 of the raw body with the same secret.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Compare it with the value after sha256= in X-TZFD-Signature.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Accept the event only when the signature matches, and ignore repeated event IDs.', 'titan-zero-scheduling-enquiries-manager' ),
    ) ),
    array( __( 'Block spam bots and a known spammer', 'titan-zero-scheduling-enquiries-manager' ), array(
        __( 'Go to Settings, then Other settings, and turn on Block spam bots.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Go to Addons, then Email Blacklist.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Enter the address, domain or @domain on its own line, then save.', 'titan-zero-scheduling-enquiries-manager' ),
    ) ),
    array( __( 'Approve or decline a booking request', 'titan-zero-scheduling-enquiries-manager' ), array(
        __( 'Go to Booking Orders and open the request.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Change each appointment’s status: Approved to accept it, or a cancelled or rejected status to decline it.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'If only some appointments are approved, the customer receives a status update listing each one.', 'titan-zero-scheduling-enquiries-manager' ),
    ) ),    array( __( 'Switch a calendar to request mode', 'titan-zero-scheduling-enquiries-manager' ), array(
        __( 'Go to Settings, then Other settings.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Under Booking intake, choose Request for the calendar, or change the default for calendars that have no setting of their own.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Click Save changes.', 'titan-zero-scheduling-enquiries-manager' ),
        __( 'Make a test booking in a private browser window. It should show as a request, not a confirmed booking.', 'titan-zero-scheduling-enquiries-manager' ),
    ) ),
);

$tzsem_help_addons = array(
    array( __( 'Activity Logs', 'titan-zero-scheduling-enquiries-manager' ), __( 'Records activity; administrators can clear the log.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Add-ons screen', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Automatically cancel pending bookings', 'titan-zero-scheduling-enquiries-manager' ), __( 'Cancels bookings still pending after the hours you set.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Cache Booking Availability', 'titan-zero-scheduling-enquiries-manager' ), __( 'Keeps a copy of availability for busy sites; cleared when bookings change.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Dashboard Widget: Upcoming appointments', 'titan-zero-scheduling-enquiries-manager' ), __( 'Shows upcoming appointments on the WordPress dashboard.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Email Blacklist', 'titan-zero-scheduling-enquiries-manager' ), __( 'Refuses public bookings from listed addresses or domains.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'FollowUp notifications for bookings', 'titan-zero-scheduling-enquiries-manager' ), __( 'Sends an email a set number of hours after the booking ends.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'iCal Export Addon', 'titan-zero-scheduling-enquiries-manager' ), __( 'Provides a calendar feed link for each calendar.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Limit the number of appointments per user', 'titan-zero-scheduling-enquiries-manager' ), __( 'Caps how many appointments one customer can book.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Missed-Call Text-Back', 'titan-zero-scheduling-enquiries-manager' ), __( 'Existing enabled legacy integrations only; accepts signed missed-call events. New activation or re-enabling is not offered.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Password for making bookings', 'titan-zero-scheduling-enquiries-manager' ), __( 'Customers must enter a password before booking.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Reminder notifications for bookings', 'titan-zero-scheduling-enquiries-manager' ), __( 'Sends an email a set number of hours before the appointment.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Single Days Selection Interface', 'titan-zero-scheduling-enquiries-manager' ), __( 'Offers an alternative time slot picker on each booking form, with its own display settings.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Addons, then each booking form', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'SMS open chat button', 'titan-zero-scheduling-enquiries-manager' ), __( 'Button that opens an SMS chat with you.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Add-ons screen', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'WhatsApp open chat button', 'titan-zero-scheduling-enquiries-manager' ), __( 'Button that opens a WhatsApp chat with you.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Add-ons screen', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'WebHook', 'titan-zero-scheduling-enquiries-manager' ), __( 'Sends signed booking events to your own system.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Add-ons screen', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Vertical Packs (industry presets)', 'titan-zero-scheduling-enquiries-manager' ), __( 'Trade presets with services, prices and reference answers.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Vertical Packs', 'titan-zero-scheduling-enquiries-manager' ) ),
    array( __( 'Preset Setup', 'titan-zero-scheduling-enquiries-manager' ), __( 'Guides local setup and offers optional detailed presets.', 'titan-zero-scheduling-enquiries-manager' ), __( 'Settings, then Preset Setup', 'titan-zero-scheduling-enquiries-manager' ) ),
);
/* Page reference: every Scheduling & Enquiries Manager page, what it is for and where it is found. */
$tzsem_help_pages = array(
    array(
        'title' => __( 'Calendars', 'titan-zero-scheduling-enquiries-manager' ),
        'rows'  => array(
            array( __( 'Calendars List', 'titan-zero-scheduling-enquiries-manager' ), __( 'Every calendar you have. Create, edit, clone or delete a calendar, and open its booking form.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Form Settings', 'titan-zero-scheduling-enquiries-manager' ), __( 'The services, booking form fields, rules, button labels, confirmation page and emails for one calendar.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Booking Orders', 'titan-zero-scheduling-enquiries-manager' ), __( 'The bookings for one calendar. Filter them, change their status, delete them or export them to CSV.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Schedule', 'titan-zero-scheduling-enquiries-manager' ), __( 'The bookings for one calendar as a calendar view. Switch to the list view with the button on the page.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Stats', 'titan-zero-scheduling-enquiries-manager' ), __( 'Booking totals for one calendar.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Add Booking', 'titan-zero-scheduling-enquiries-manager' ), __( 'Enter a booking by hand, for example for a phone or walk-in customer.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Block Times', 'titan-zero-scheduling-enquiries-manager' ), __( 'Stop customers booking chosen dates or times, for example holidays or staff leave.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Publish', 'titan-zero-scheduling-enquiries-manager' ), __( 'The shortcode for one calendar, for example [TZSEM_SCHEDULING id="5"]. Paste it into a page or post.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),
    array(
        'title' => __( 'Scheduling & Enquiries Manager menu', 'titan-zero-scheduling-enquiries-manager' ),
        'rows'  => array(
            array( __( 'Dashboard', 'titan-zero-scheduling-enquiries-manager' ), __( 'Set up Scheduling & Enquiries Manager (Start setup opens the setup wizard), at-a-glance counts, and the next appointments.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ), __( 'Every booking from every calendar, in Day, Week or Month view. Filter to one calendar, and open a booking to go to its Booking Orders. Manage calendars opens the Calendars List, where you create, edit, clone or delete a calendar.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Bookings', 'titan-zero-scheduling-enquiries-manager' ), __( 'Upcoming bookings from every calendar, with a button to open each calendar’s Booking Orders.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Services', 'titan-zero-scheduling-enquiries-manager' ), __( 'The services each calendar offers, with address, location, price, duration and capacity. Use Address to set where a service is given, and Edit calendar to change its other settings.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Workers & locations', 'titan-zero-scheduling-enquiries-manager' ), __( 'One page with three tabs. Team lists the workers, with their hours, days off and contact details, and the availability preview. Locations lists the places where they are based, with address, phone, timezone and postcodes covered. Equipment & rooms lists the resources bookings use. None of these change existing bookings.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Addons', 'titan-zero-scheduling-enquiries-manager' ), __( 'Switch add-ons on or off, and set each add-on’s options.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Settings', 'titan-zero-scheduling-enquiries-manager' ), __( 'The settings sections include General, Booking rules, Business hours, Notifications, Integrations and Advanced.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),
    array(
        'title' => __( 'Setup', 'titan-zero-scheduling-enquiries-manager' ),
        'rows'  => array(
            array( __( 'Preset Setup', 'titan-zero-scheduling-enquiries-manager' ), __( 'Starts a calendar from a vertical preset: its services, answers and example prices. It also asks whether bookings are instant or held as requests. Review every item before anything is saved.', 'titan-zero-scheduling-enquiries-manager' ) ),
            array( __( 'Vertical Packs', 'titan-zero-scheduling-enquiries-manager' ), __( 'The industry packs in this build. Install one to add its services and answers.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),
    array(
        'title' => __( 'WordPress dashboard', 'titan-zero-scheduling-enquiries-manager' ),
        'rows'  => array(
            array( __( 'Upcoming appointments widget', 'titan-zero-scheduling-enquiries-manager' ), __( 'Shows the next bookings on the WordPress Dashboard. Turn it on under Addons, in Dashboard Widget.', 'titan-zero-scheduling-enquiries-manager' ) ),
        ),
    ),
);
?>

<div class="wrap tzsem-help-wrap">
    <?php TZSEM_Local_Brand::logo_img(); ?>
    <?php TZSEM_Local_Brand::help_gallery(); ?>
    <h1 class="wp-heading-inline"><?php echo wp_kses( TZSEM_UI_Graphics::brand_html( 'support' ), TZSEM_UI_Graphics::allowed_html() ); ?><?php esc_html_e( 'Help and FAQ', 'titan-zero-scheduling-enquiries-manager' ); ?></h1>
    <hr class="wp-header-end">

    <div class="notice notice-info inline tzsem-help-notice">
        <p><?php esc_html_e( 'Search below first. If you still need help, contact support.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
        <p><a href="<?php echo esc_url( $tzsem_help_support_url ); ?>" target="_blank" rel="noopener" class="button button-primary"><?php esc_html_e( 'Contact support', 'titan-zero-scheduling-enquiries-manager' ); ?></a></p>
    </div>

    <figure class="tzsem-help-figure"><img src="<?php echo esc_url( plugins_url( 'images/brand/marketing/workflow-overview-1600x1000.svg', __FILE__ ) ); ?>" alt="<?php echo esc_attr__( 'Workflow overview: an enquiry is captured by phone, message or website, the next step is prepared as a quote summary and reviewed before sending, and appointment options are checked for availability before the booking is confirmed.', 'titan-zero-scheduling-enquiries-manager' ); ?>" width="1600" height="1000" loading="lazy" decoding="async" /></figure>

    <div class="postbox tzsem-help-search">
        <label for="tzsem-help-search-input"><?php esc_html_e( 'Search the help', 'titan-zero-scheduling-enquiries-manager' ); ?></label>
        <input type="search" id="tzsem-help-search-input" class="regular-text" placeholder="<?php esc_attr_e( 'Try: email, reminder, shortcode', 'titan-zero-scheduling-enquiries-manager' ); ?>">
        <p class="description"><?php esc_html_e( 'Use one or two keywords. Results from every section are shown together.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
        <p id="tzsem-help-empty" class="tzsem-help-empty tzsem-help-hidden"><?php esc_html_e( 'No matches. Try a shorter word, or browse the sections below.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
    </div>

    <nav class="tzsem-help-toc" aria-label="<?php esc_attr_e( 'Sections', 'titan-zero-scheduling-enquiries-manager' ); ?>">
        <ul>
            <li><a href="#tzsem-help-guides"><?php esc_html_e( 'Step-by-step guides', 'titan-zero-scheduling-enquiries-manager' ); ?></a></li>
            <?php foreach ( $tzsem_help_sections as $tzsem_section ) : ?>
                <li><a href="<?php echo esc_url( '#tzsem-help-' . sanitize_html_class( $tzsem_section['id'] ) ); ?>"><?php echo esc_html( $tzsem_section['title'] ); ?></a></li>
            <?php endforeach; ?>
            <li><a href="#tzsem-help-pages"><?php esc_html_e( 'Page reference', 'titan-zero-scheduling-enquiries-manager' ); ?></a></li>
            <li><a href="#tzsem-help-addons"><?php esc_html_e( 'Add-on reference', 'titan-zero-scheduling-enquiries-manager' ); ?></a></li>
            <li><a href="#tzsem-help-about"><?php esc_html_e( 'About and Founder\'s Covenant', 'titan-zero-scheduling-enquiries-manager' ); ?></a></li>
        </ul>
    </nav>

    <div id="tzsem-help-content">

        <h2 id="tzsem-help-guides"><?php esc_html_e( 'Step-by-step guides', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
        <div class="tzsem-help-section">
            <?php foreach ( $tzsem_help_guides as $tzsem_guide ) : ?>
                <details class="tzsem-help-item">
                    <summary><?php echo esc_html( $tzsem_guide[0] ); ?></summary>
                    <ol>
                        <?php foreach ( $tzsem_guide[1] as $tzsem_step ) : ?>
                            <li><?php echo esc_html( $tzsem_step ); ?></li>
                        <?php endforeach; ?>
                    </ol>
                </details>
            <?php endforeach; ?>
        </div>

        <?php foreach ( $tzsem_help_sections as $tzsem_section ) : ?>
            <h2 id="tzsem-help-<?php echo esc_attr( $tzsem_section['id'] ); ?>"><?php echo esc_html( $tzsem_section['title'] ); ?></h2>
            <div class="tzsem-help-section">
                <?php foreach ( $tzsem_section['items'] as $tzsem_item ) : ?>
                    <details class="tzsem-help-item">
                        <summary><?php echo esc_html( $tzsem_item[0] ); ?></summary>
                        <div class="tzsem-help-answer"><?php echo wp_kses( $tzsem_item[1], array( 'code' => array(), 'strong' => array(), 'em' => array() ) ); ?></div>
                    </details>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>

        <h2 id="tzsem-help-pages"><?php esc_html_e( 'Page reference', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
        <div class="tzsem-help-section">
            <p><?php esc_html_e( 'Each page of Scheduling & Enquiries Manager, what it is for, and where to find it. The Scheduling & Enquiries Manager menu lists the main pages; the Settings tabs hold the rest.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
            <?php foreach ( $tzsem_help_pages as $tzsem_page_area ) : ?>
                <h3><?php echo esc_html( $tzsem_page_area['title'] ); ?></h3>
                <table class="widefat striped tzsem-help-table">
                    <thead>
                        <tr>
                            <th style="width:260px;"><?php esc_html_e( 'Page', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                            <th><?php esc_html_e( 'What it is for', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $tzsem_page_area['rows'] as $tzsem_page_row ) : ?>
                        <tr>
                            <td><strong><?php echo esc_html( $tzsem_page_row[0] ); ?></strong></td>
                            <td><?php echo esc_html( $tzsem_page_row[1] ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endforeach; ?>
        </div>

        <h2 id="tzsem-help-addons"><?php esc_html_e( 'Add-on reference', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
        <div class="tzsem-help-section">
            <table class="widefat striped tzsem-help-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e( 'Add-on', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <th><?php esc_html_e( 'What it does', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <th><?php esc_html_e( 'Where to set it up', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $tzsem_help_addons as $tzsem_addon ) : ?>
                        <tr class="tzsem-help-item">
                            <td><?php echo esc_html( $tzsem_addon[0] ); ?></td>
                            <td><?php echo esc_html( $tzsem_addon[1] ); ?></td>
                            <td><?php echo esc_html( $tzsem_addon[2] ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php
    // Issue #701: About and the Founder's Covenant, outside the searchable help items so search never hides it.
    require_once __DIR__ . '/includes/class-tzsem-founder-covenant.php';
    TZSEM_Founder_Covenant::render( $tzsem_help_support_url );
    ?>

    <div class="tzsem-help-footer">
        <a href="<?php echo esc_url( $tzsem_help_support_url ); ?>" target="_blank" rel="noopener" class="button button-secondary"><?php esc_html_e( 'Help centre', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
        <a href="<?php echo esc_url( $tzsem_help_support_url ); ?>" target="_blank" rel="noopener" class="button button-primary"><?php esc_html_e( 'Contact support', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
        <span class="description"><?php esc_html_e( 'The readme.txt file in the plugin folder has installation notes and the changelog.', 'titan-zero-scheduling-enquiries-manager' ); ?></span>
    </div>
</div>




