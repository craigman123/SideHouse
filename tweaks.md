# Tweaks (from meeting) - spec for Copilot, one item at a time

Money-related items (5, 9, 11) need a review pass before production. Item 7 is cancelled. 12 items total.

## 1. Staff: Allow booking cancellation ---- ✅
- Staff can cancel any booking, any time.
- Paid bookings: auto-refund to credits.
- Reason: optional (logged in Activity Logs either way).
- Customer is notified by email and in-app notice.
- Bookings that are part of an open play (joined players): blocked for staff, owner and admin only.

## 2. Admin: Change overview to system integrity view ---- ✅
- Replaces the current admin overview (Copilot: check what the old overview shows before replacing it).
- Checks: Security (MFA, failed logins) and System health (errors, queue).
- Read-only, only shows problems.

## 3. Shared: Court player count (staff view of players on a court) ---- ✅
- Not a new role. Staff can see how many players are playing on each court.
- Live: who is on each court right now.
- Count = number of players entered on the booking.
- Shown on the bookings calendar.

## 4. Shared: Text alignment on tables
- Data tables use the Customers table as the reference: text columns are left-aligned, numeric columns are right-aligned in both headers and cells, and the row-number column stays left-aligned.
- Use a shared opt-in table class and numeric-column modifier. Keep mixed text-and-number columns left-aligned.

## 5. Owner and Admin: Giveaway card and coupon ---- ✅
- Admin and owner can give away cards and coupons using the member's email.
- Card = membership card (gives a membership).
- Coupon types: all.
- Recipients: selected customers, sometimes everyone.
- Recipient is notified by email and in-app notice.
- Limits admin/owner can set: expiry date, one-time use.
- Every giveaway is logged in Activity Logs (who gave what to whom).
- Giving to everyone needs a confirm step.
- Member sees the received membership card in their own membership list and in Customer View (item 12).

## 6. Owner and Admin: Able to hide Memberships ---- ✅
- Hides the whole memberships section (not individual plans).
- Hidden from everyone except owner and admin.
- Existing membership holders keep their membership and still see it.
- Hide is its own toggle in admin settings.
- Direct visit to the memberships link while hidden redirects to the home page (enforce on the server).

## 7. Owner and Admin: Disable Membership Purchasing ---- ✅
- CANCELLED by user. Do not build.

## 8. Owner and Admin: Add Absolute and Minimal announcements ---- ✅
- Two announcement types, audience: customers only.
- Absolute: shown directly on the user overview (dashboard) in the empty space, and also listed in Announcements.
- Minimal: only appears inside Announcements (not on the dashboard).
- Several Absolute announcements can be active; the dashboard shows them in a carousel, 5 seconds each, then auto-advances to the next.
- Start and end: both a start/end date schedule and a manual on/off.
- Minimal content: title and message only.
- Absolute content: title, message, and an icon chosen from the SVG icons already in the system (no image upload).

## 9. Owner and Admin: Giveaway coupons option (CHANGE OF PLAN: lives inside Memberships, not Customer View) ---- ✅
- Owner and admin only.
- A "Giveaway Coupons" button inside the Memberships page.
- Clicking it enters giveaway mode: the cards and coupons are greyed out with a backdrop; clicking one makes it glow in its own color like a selection.
- Beside the button, a hidden "Giveaway List" (expandable) ranks customers by categories: highest purchase, highest bookings, highest wins, longest playtime, etc.
- Giving can use existing coupons or create a new coupon on the spot.
- Builds on item 5 (giveaway by member email, log in Activity Logs, confirm for bulk).
- Giveaway List picks the recipients: tick customers in the list, then confirm to give the selected cards/coupons.
- Launch categories: highest purchase, highest bookings, highest wins, longest playtime.
- Rankings cover all time.

## 10. User: Add User Ads ---- ✅
- Same feature as the Absolute announcements in item 8 (not a separate system, no third-party ads).
- Absolute announcements show on the user dashboard styled like ads.
- Dashboard only. Owner and admin only can create and manage.
- Look: wide banner card with the icon on the left (title and message beside it), inside the 5-second carousel from item 8.
- Customers can't close it.

## 11. Bookings: Manual Booking and Closed Dates deletion (= remove the old config panels) ---- ✅
- Remove the Manual Booking and Closed Dates panels from the owner/admin configuration; they are useless now.
- Reason: on the Bookings page, walk-ins and closed dates/times can be made directly on the calendar.
- Manual bookings have no payment, so nothing is refunded or credited back.
- Remove only the panels (UI and routes). Keep all existing manual bookings and closed dates saved and working; no data deleted, no migrations.
- Walk-ins and closed dates on the Bookings calendar stay owner and admin only.

## 12. Landing: Christmas UI change
- Look: snowfall animation, Christmas colors (red/green/gold), decorations (lights, ornaments, garland). No banner/promo text.
- Applies to the landing page and the login/register pages only (not dashboards).
- Manual on/off toggle for owner and admin (no automatic date range).

# SPOTTED BUGS (investigate first, then fix)

Rule for every bug below: Step 0 is read-only investigation. Report the root cause, wait for approval if the fix touches payments or credits, then fix. No migrations, no writes to the production database, tests on SQLite :memory:. Money-related: needs a review pass before production.

## B1. Cancelling a booking returns credit to the wrong credit type ----- ✅
Bug: a booking paid with given credit, when cancelled, comes back as reserved credit. It must stay given credit.

Expected refund rule on cancel (each part goes back to where it came from):
- Paid with given credit only: all of it returns as given credit.
- Paid with QRPH only: all of it becomes reserved credit.
- Paid with QRPH + given credit: the QRPH part becomes reserved credit, the given part returns as given credit.
- Paid with reserved credit only: returns as reserved credit.
- Paid with QRPH + given + reserved: the QRPH part and the reserved part both become reserved credit, the given part returns as given credit.

Step 0 (read-only): find the cancel/refund code path (customer cancel, staff cancel from item 1, admin cancel, open play, move) and report: how the payment split is stored (per booking: QRPH amount, given credit amount, reserved credit amount?), where the refund type is decided, and why given credit is turned into reserved. Check whether bookings made before this fix have a usable split, or only a single total.
Fix: refund per part by the rule above, in one shared place used by every cancel path. Must be safe to run twice (no double refund). Add a Activity Log line showing the split refunded.
Tests: one per case above, plus double-cancel does nothing, plus every cancel path uses the same rule.
Don't change: how bookings are paid, prices, receipts, existing credit balances.
Open question for Craig: for old bookings with no stored split, what should happen? (Copilot: report what data exists first.)

## B2. Moving a booking fails (confirm dialog blocks the move) ----- ✅
Screenshot facts (admin, Bookings calendar, drag a booking to a new slot): "Confirm booking move" dialog for a booking moving from 2026-12-02 17:00-18:00 to 2026-12-03 16:00-17:00.
- Current amount P200.00, new amount P200.00, with the text "Price check failed" and a "Retry price check" link.
- Message "Paid by QR. The amount can't change."
- Message "This paid booking is in the past. Moving it won't change its payment status."
- Red message: "This booking was paid with credit. Credit restoration is not available yet."
- The "Confirm move" button looks disabled.
- Two "Calendar event updated." toasts show at the same time, even though the move did not go through.

What looks wrong (to confirm, not assume):
- The messages contradict each other: "Paid by QR" and "paid with credit" for the same booking. This is probably a mixed payment, and the dialog may not handle that.
- The amount is the same (P200 to P200), so no credit or refund should be needed. The "credit restoration is not available yet" guard seems to block the move even when nothing needs restoring.
- "Price check failed" may be a failed request, or a price rule failing for the new slot. It is unclear which.
- The "Calendar event updated." toasts may be firing on the drag, before the move is confirmed.

Step 0 (read-only): report the route and controller for the move, the front-end dialog logic, what "Price check failed" is (request error or rule), what exactly disables Confirm move, whether the "past booking" and "paid with credit" checks are what block it, and why the toast shows before confirming. Test the cases: unpaid, paid QRPH, paid given credit, paid mixed, future vs past booking, same price vs different price.
Fix: a move with the same amount never needs credit restoration and must be allowed. Keep real blocks only where money would need to change. Make the dialog messages consistent for mixed payments. Show the "updated" toast only after a successful move. Do not change payment status, amounts or credits on a move (unless the old rule says otherwise: report first).
Tests: each case above on SQLite; existing booking tests keep passing, say which changed.
Don't change: placement and finalize rules, payments, receipts, credits, migrations.
Open question for Craig: should moving a booking to a slot with a different price be blocked for paid bookings, or charge/refund the difference? (Copilot: report current behavior first.)

## B3. QR code does not load on the payment waiting page ----- ✅
- Page: `/book/bookings/{id}/waiting` ("Almost there", QR Ph payment).
- Console: "Failed to load resource: the server responded with a status of 403" for `/guest-book/payment/qrph`, then "QR loading error: QR generation failed" at `qr-cache.js` (`QRLoader.load`).
- The page shows "Couldn't load your QR code. Please try again." and the slot hold timer keeps running.

Step 0 (read-only): find the route, controller and middleware for `/guest-book/payment/qrph`. Say exactly what returns 403 (middleware, policy, guard, signed URL, CSRF, rate limit, or the payment provider's response). Explain why the logged-in page `/book/bookings/{id}/waiting` calls a `/guest-book/` URL and whether that is the right route for a logged-in customer. Read `qr-cache.js` and show how it builds the request (URL, headers, credentials) and handles errors and retries. Check with `git diff` whether the uncommitted refund changes could cause this. Say whether it fails for guests, customers, staff and all bookings or only some. If `MULTI_GUARD_ENABLED` matters, test with true and false.

Fix (after reporting):
- Make a logged-in customer able to load the QR for their own booking, and keep guests working for their own booking.
- Keep access control: nobody can load a QR for someone else's booking.
- On failure, show a clear message and let "Try again" actually retry. Do not leave the customer stuck with a running hold timer.

Tests (SQLite): customer loads QR for own booking, guest loads QR for own booking, a different user gets 403, and the error state shows the retry message. Run the booking, open play and user ranks tests, then the full suite with `MULTI_GUARD_ENABLED` true and false.

Don't change: prices, how bookings are paid, receipts, credits, placement and finalize rules, Switch access, MFA, migrations.
