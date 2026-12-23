# Read-only local automations and worker authority (replacement for #646)

The operations monitor lists saved local reminder, booking follow-up and pending cancellation selections and timing, scoped to the current company. It offers no new switch, loads no provider add-on for the view, and does not promise scheduling or recipient delivery. Existing settings remain the configuration interface. No missed-call text-back or voice capability is added or advertised.

Local timed notification hooks are registered independently of the currently selected company. Scheduling and delivery check the actual booking/form company and its current persisted allowlisted add-on selection. Before handing mail to WordPress, the delivery path rechecks enablement. No hosted AI/connector call or SMS is used. A mail operation already handed to WordPress cannot be recalled, and local mail acceptance is not recipient delivery.

Pending cancellation uses the exact stored booking revision from the worker's scan. The existing canonical status transaction rechecks enabled state and the exact all-Pending row under the same capacity/authority/row locks; an approved, edited, foreign or Off record is not cancelled by a stale worker. No fallback to an ordinary unrestricted admin status mutation.

This is not a full delivery exactly-once guarantee or a new automation switch. Existing retry/replay, mail transport delivery and scheduler/site-specific operational verification remain distinct gates.
