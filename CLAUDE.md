# CLAUDE.md

Laravel 12 app: social media team + client workflow for MegaTechzy, live at
https://workflow.megatechzy.com. Setup, deploy steps and open items: `docs/DEV-NOTES.md`.

## How the owner wants to work

- Replies in short, simple Hinglish. App text and code stay in English.
- Commit and deploy only when the owner says so (they usually batch it: "commit, deploy baad me ek sath").
- Never put secrets (API keys, VAPID private key, passwords) in chat or in git; the owner pastes them into the server `.env`.
- Hosting: BigRock VPS with HestiaCP since 2026-11-28 (see `docs/DEV-NOTES.md`). Deploy = push `main`;
  the server pulls it within a minute. Do not fire many requests at the old cPanel host: its firewall blocks the IP.
- Cron: `php artisan schedule:run` every minute on the VPS; jobs are scheduled in `routes/console.php`
  (the 9 am task digest is `tasks:remind`). Ask before adding other cron jobs.
- Before building, push back on parts that are not needed; keep changes small and tested (`php artisan test`).

## Product rules (decided with the owner)

- Flow: SMM creates calendar → Ops Manager approves whole calendar → Customer approves each row
  (Approve, or Revision with a comment) → tasks auto-assigned (Reel → Video Editor, Post/Carousel →
  Graphic Designer, least-loaded; deadline = post date − 2 days) → Designer/Editor uploads files only →
  SMM approves (caption, hashtags, approver are SMM's) → Customer approves → Scheduled → Published → points.
- Partial approval: a row gets its task as soon as the Customer approves it (one message per member); the calendar shows "Partially approved ·
  Reel pending, Post revision…" (list + page). Revisions still go back to the SMM only once every row is checked; rows with a task are then locked
  (no edit / delete, the Draft calendar only Admin can delete) and their work goes on. Nothing left to answer after a fix: Ops approval is final.
- Customer row check: rows can be ticked and approved together; a Reel whose client video is not ready can be
  "Video later" (calendar still gets approved, no task for it) and is approved on the approved calendar later, which makes its task.
  Approvals list: client + format (Post / Carousel / Reel) filters + tick and approve together (SMM step or Customer step); revisions stay one by one.
- AI for drafts only (team checks and posts): "Write with AI" on Comments and Reviews replies; "Generate with AI" on a post (SMM) fills caption + hashtags from the calendar row via Groq
  (free plan, `GROQ_API_KEY`, model `GROQ_MODEL`), in one of the client's ticked "Caption languages" (picked next to the button) and following its "Caption style" (Clients > Edit, wins over the default
  8-12 full lines / 120-200 words, search friendly: hook with the searched words + city, 3-5 natural keywords, CTA, max 3 emojis,
  8-15 topic/niche/city hashtags). Owner's rule: at least 6 lines and 80 words; a shorter answer is asked once more.
  Default model `openai/gpt-oss-120b`. Nothing is saved until the SMM saves.
- Change after approval ("Need a change?" on an Approved / Scheduled post, not once it is live on FB / IG; cancels its FB / IG schedule):
  "Revision" (brand SMM, Admin or the brand's Customer) = full round again (Designer V2 → SMM → Customer);
  "Send back for changes" (SMM / Admin, small fix like a logo or number) = Designer V2 → the SMM's approval is final (`contents.minor_fix`).
  Designers / Editors replace files only before the SMM's review.
- Quick post (permission "Quick post", Admin gives it in Roles / Users > Edit; button on Calendars + Schedule): the SMM uploads a ready photo /
  carousel / reel + caption for a brand and date → Approved at once (no designer task, no Customer approval), added to that month's
  calendar (made Approved if none) as a row marked "Quick post", then published with the normal FB / IG buttons.
- No caption, no scheduling: the manual "Scheduled" step and Facebook / Instagram publish (now or scheduled) need a caption on the current version.
- One content format per calendar row; platforms can be several. A same-day Post and Reel are two rows.
- Draft rows may have no date (import or form); every row needs a date before the calendar is submitted.
- Roles: Admin, Operation Manager (`manager`), Social Media Manager, Graphic Designer, Video Editor, Customer (`client`).
- CRM (branch `crm`, built step by step): role Sales Executive (`sales_executive`) gets only "CRM: own leads" (`crm_access`; optional WhatsApp inbox, own leads only,
  `Permission::allowedFor`). Ops Manager is not used for the CRM: Admin sees all leads, assigns, imports and converts Won leads;
  unassigned leads go to Admin. `RestrictSalesExecutive` lets them open only the pages in its ALLOWED list (Home, Chat "All team"
  group only, Leaderboard, Profile, Notifications, check-in); add each CRM page there. No brands, no content.
  Sales Executive menu: Home (= the Sales Dashboard, with check in / out), Chat, Sales (My Leads, Follow-ups: `Navigation::SALES_PAGES`, Documents);
  phone bar Home, My Leads, Follow-ups, Chat, More. Admin's Sales: Dashboard, Leads (all), Follow-ups, Email, Documents. WhatsApp sits above Chat (top of the menu, outside the sections) for everyone with the inbox.
  Sales > Dashboard (`/crm/dashboard`, `CrmDashboardController`): last 30 days vs the 30 before (new leads, Won + %, follow-ups today / missed;
  Admin also money received from Billing receipts), leads-per-day dot chart, a tip from the numbers (no AI), open leads by stage, today's work,
  recent activity, next 7 days' follow-ups, lead sources. Own leads for a Sales Executive (it is their Home; `/crm/dashboard` sends them there); Admin everyone or one person.
  Admin's Home has two tabs (`dashboard/_tabs`): Overview (`AdminHome`) and Sales (`/dashboard?tab=sales`, the same Sales Dashboard).
  Every new lead goes through `App\Support\LeadIntake` (website `/enquiry` too): assigned to the least-loaded active Sales Executive, else Admin;
  the same number again is saved as a duplicate of the first lead (a Lost one opens again as New); added by hand, a repeat number is refused.
  WhatsApp for sales (one company number): Admin can give a Sales Executive "WhatsApp inbox" (Roles or Users > Edit); they see, reply to and
  get alerts for only the chats of their own leads (`WhatsAppChat::visibleTo`: lead phone or the lead's chat), "New WhatsApp" only to their own
  leads' numbers; Sales 1 never sees Sales 2's chats; a reassigned lead's chat moves with it; unknown numbers stay with the Admin / Ops.
  Sales templates in the ready list (sent by hand from the chat, all worded as Utility): missed_call, package_details (PDF), sales_proposal (PDF),
  meeting_confirmed, enquiry_follow_up (Meta may make this one Marketing).
  `/crm/leads` (stage tabs, search, follow-up due), lead page (Call / WhatsApp, stage, Lost needs a reason, notes with quick notes, first note
  makes New → Contacted, follow-ups, history, Admin "Give to" + "Make client" when Won), `/crm/follow-ups` (Missed / Today / Upcoming).
  The old `/leads` page redirects there. Local demo data: `CrmDemoSeeder` (never in production).
  Sales > Email (`/crm/email`, permission "Sales email" `sales_email`: Admin, and Sales Executives once given): one shared `sales@` mailbox on the VPS
  (`SALES_MAIL_USERNAME` / `SALES_MAIL_PASSWORD` in the `.env`; IMAP 993 read with FT_PEEK via `webklex/php-imap`, sent over smtps 465 with the `sales` mailer,
  a copy put in the mailbox's Sent). `mail:sales` every 2 min (`SalesEmails::sync`) saves new mail (plain text only), one conversation per address, read state shared;
  a sender that is a lead's email → lead history + alert to its assignee + Admins (unassigned: everyone with the permission). Replies are threaded
  (In-Reply-To / References) and signed with the sender's name; "Sent by" shows who. Lead page has an "Email" button. Attachments max 5 × 10 MB.
  Sales > Documents (`/crm/documents`, `SalesDocument`, Admin + Sales Executives, under More on the phone): one common set of files (PDF, photos,
  videos, Word, Excel, PPT; max 100 MB) in folders; only the Admin uploads, edits and deletes. Open = the browser's own preview; "WhatsApp" on a phone
  shares the file itself (share menu), elsewhere opens WhatsApp with the title + a 7-day signed link (`/d/{id}`, no login). The lead page has
  "Send a document on WhatsApp" (wa.me to the lead's number with the link). These files stay on the server (not offloaded).
  Lead details can be edited (Edit on the lead page; a number that is another lead is refused; history says what changed).
  www.megatechzy.com's `api/contact.php` (repo mt_website) also posts each valid enquiry to `/webhooks/website-lead`
  (header `X-Lead-Token` = `WEBSITE_LEAD_TOKEN`; the website keeps it in `includes/workflow-config.php`, not in git); its mail goes on as before.
  `crm:followups` at 09:00: each person's follow-ups due today + missed (open leads), Admin a bell for the team's missed ones.
  DPDP (website privacy policy, `Lead::PRIVACY_URL` / `PRIVACY_VERSION`): `/enquiry` needs the consent tick (saved in the lead's history);
  Cloudflare Turnstile there when `TURNSTILE_SITE_KEY` + `TURNSTILE_SECRET_KEY` are set (Cloudflare down = the enquiry still goes in).
  `crm:delete-old` at 03:30 deletes a lead 2 years after the last enquiry of its number (with its repeats, history, follow-ups),
  never one made client or Won.
  ₹499 Instagram audit (`AuditSales`, `AuditOrder`; public `/audit?utm_content=AD`, in Hinglish, opened from www.megatechzy.com/audit): the form makes a lead
  (website channel, "₹499 audit · Reel 1"; the same number unpaid within a day = same order), then Cashfree (order id `wfa_{id}_{random}`, same webhook as bills; test keys never on
  the live site), then the website's thank-you page. Paid = badge + history on the lead, Admin + assignee told, deadline 48 hours after the payment, a follow-up one day before it.
  Lead page: "Audit sent", Admin "Mark refunded" (the money goes back in Cashfree). Leads filter "₹499 audit" shows forms + paid per ad. Not in Billing.
  No Turnstile on this form (fails in some in-app browsers; honeypot + throttle instead), so no automatic WhatsApp welcome for its leads.
- Customer's Home "Your to-do" (`DashboardController::customerTodo`, `dashboard/_customer-todo`; left column, package then bills on the right): posts to review (Review), calendars to check,
  "Video later" Reels (Upload reel: the video straight into that row, then Approve = its task); also approved Reels (late ones too) with no video
  whose editor has not started (Upload reel only, for the editor). Only these three (owner's rule), plus "Reshoot needed" (below).
  Reshoot (`App\Models\Reshoot`, task page under "Files for this post"): the Reel's editor (or Admin) asks the Customer directly for a new video with a
  reason + message (bell / push / email, Home, WhatsApp `reshoot_needed`, normal text inside 24 h); Admin / Ops / brand SMMs are told. `tasks.waiting_since`
  set = "Waiting for client": not late, no reminders. A new video under the post (Customer's upload, or the team's "Post" picker) ends it: older files get
  "Old", deadline at least 2 days away, planners warned when the post date is at risk. Uploading the Reel anyway or "Cancel request" also ends it.
  Team (not Designers / Editors, not the Customer) puts any Brand file under a post with the "Post" picker on Assets (`assets.link`; the row's
  Designer / Editor is told), for files the Customer sent to Brand files.
- Admin's Home (`App\Support\AdminHome`, `dashboard/admin`; everyone else keeps `dashboard.blade.php`): cards (payment pending, received this month, follow-ups, late tasks),
  "Needs you today" (only what is pending, one line per kind with a count), "Team today" (check-in, pending + late tasks), Pending bills (sent, unpaid, oldest due first),
  This week, Brands (most behind first). No charts there: they are on Sales > Dashboard.
- Task page: "Files for this post" shows the row's files (Customer / team uploads: picture or video player + Download) above the upload box;
  the Tasks list tags rows that have files. The Designer / Editor of a row can always open its files.
- Designers/Editors never see caption, hashtags or approver, and only see formats for their role.
  In Calendars and Schedule they see only the rows whose task is assigned to them.
- Draft calendars are visible only to their creator, Admin and Ops Manager.
- Delete calendar: a Draft by whoever may edit it; any other status by Admin only, never once a post of it is Published or live on FB / IG
  (its tasks, posts, uploaded files, FB / IG queue and unsent GBP posts go with it).
- Calendars list = month tabs for last / this / next month (+ the one after) when they have calendars (count + a dot when one waits for someone),
  other months in a "More months" dropdown, "All" = every month; opens on the coming month (else this month, else the newest).
- Inside a calendar: row filters Format, Customer check, Work stage and Assigned to (the last two only with task columns, not for the Customer;
  only choices that the calendar has); Sr. No. keeps the row's number in the full calendar.
- Admin > Users: team members get "Brands"; auto-assign and the default approver follow them. A Social
  Media Manager with brands sees only those brands (calendars, approvals, schedule, chat, assets, reports).
  The brand's SMM handles its posts start to end (owner's rule): a new upload's approver is the brand SMM (the calendar's
  maker first when they are one), and every SMM of the brand may review its posts (Approve button, Approvals list, Home), whoever made the calendar.
- Internal brand (Clients > Edit, e.g. Mega Techzy): no Customer step; Ops approval assigns tasks, SMM approval = Approved.
- Chat groups: All team, per brand Client group and Internal. Customers get no chat push 22:00–09:00.
  "Discuss in chat" adds a post card to a message; SMM/Ops/Admin can also pick a post inside chat.
- Notifications are required: every role (Admin too), phone and laptop, sees a full-screen
  gate (`layouts/_push-gate`) until push is allowed on that device.
- Design: clean light (+ dark mode), logo colours teal `#0A7A6C` and amber `#F5A800`, icons not emojis, phone first (PWA).
- Back: a page opened from another one (calendar, task, post, forms) has "← Label" above its title (`<x-back :href label>` as the first line of
  the header slot): back to the page it came from (keeps its tab / filter), else to `href`. Menu pages have none.
- No browser popups: ask with `data-confirm="…"` on a form or submit button, and tell with `appAlert('…')`
  (`resources/js/confirm-dialog.js`, a centered dialog; a question starting with Delete / Remove / Reject gets a red button). Never `confirm()` / `alert()`.
- A form refused with 403 / 419 / 422 (old tab, second tap, session ran out) goes back to its page with a `popup` (bootstrap/app.php); GET pages and JSON calls keep their plain status
- Settings > Problem log (Admin, `App\Support\ProblemLog`): app errors (every reported exception), refused forms, background job errors and
  uploads that broke on the way (reported by the browser, `upload-progress.js`, also later once the internet is back). One line per problem and person
  with a count, Solved (reopens when it happens again), 30 days. Never store form data, SQL values, query strings or tokens there.
- Uploads in pieces (logged in): each file goes first in 5 MB pieces to `/upload-chunk` (`ChunkedUploads`, local `chunks/{user}/{id}/`); a broken piece is
  sent again by itself (wait 2 s → 30 s, waits for the internet to come back; gives up after 10 min with no piece through, then "Try again" goes on from
  that piece). The form then carries `_chunked[n][field|id|total|name|type]`, and `AssembleChunkedUploads` joins the pieces into a normal upload for the
  controller (a missing piece = "did not arrive completely"). Unfinished pieces go after a day (`storage:cleanup`). Made for Jio's bad route to the VPS
  and for Cloudflare's 100 MB per-request limit. Real visitor IP: `trustProxies` = Cloudflare's ranges + localhost (bootstrap/app.php).
- Uploads (`upload-progress.js`): every file goes as it was picked (owner's rule: no resizing or JPG conversion of post pictures; max 10 MB each). No byte sent for 3 minutes = "Connection stopped" + Try again; no answer 2 min after the
  last byte (video 5 min) = "No answer" + Reload (never sent again: it could save twice). Both go to the Problem log.

- Packages (Admin > Packages, from the PDF): each client has one. Price only for Admin, roles with
  "See package prices" (Ops Manager by default) and the client's own Customer. Calendar page shows
  posts vs package quota; Designers/Editors see no services list.
  Clients > Edit "Monthly price" (Admin only): package price or the client's own `custom_price` (`Client::monthlyPrice()`: bills, lists, Customer's Home).
  A package price change skips clients with a custom price; changing it on the client updates only bills not sent yet; another package picked by someone else (not the Admin) ends it.
- Check-in first (owner's rule, `RequireCheckIn`, `business.check_in_gate`, off in tests except `CheckInGateTest`): every team member, Admin too
  (not the Customer), opening any page before today's check-in goes to `/check-in` and after it on to that page. Not on Sundays, not on a day the
  Admin already marked (half day / leave). Only page opens are stopped (no JSON calls, uploads, pictures).
  After check-in the big card goes; "In 12:11 PM · Check out" sits next to Log out (sidebar + phone More, `attendance/_line`).
- Module 7 (Admin only): Attendance (team checks in on Home; Sundays off), Salary = monthly × paid
  days ÷ working days (half day ½, leave/no check-in 0), Billing (one bill per client per month at
  package price, due on the 5th, or one-off invoices), payments give receipts, Expenses + month profit.
  Invoice/receipt numbers continue the old Refrens series (A00324 / A00039); PDF made in the browser.
  Billing flow (`App\Support\Billing`): `billing:monthly` on the 1st at 09:00 makes each package client's bill "Not sent":
  package line + last month's Meta ads spend of its ad account (when linked) + "Previous balance" lines of older sent bills
  still unpaid (no GST on those). The Admin is told, edits it (Edit bill: ad spend, extras, amounts) and sends it (Send / Send all /
  Save & send); only then the Customer sees it and is told, and the old bills become "Moved" (no payments or reminders there).
  `billing:reminders` at 10:00: 2 days before the due date, on it, then every 3 days overdue, + an Admin summary.
  The same days on WhatsApp to the client's phone once Meta has approved `payment_reminder` (`WhatsAppSend::paymentReminders`).
  Pay online (`App\Support\OnlinePay`): one company at a time, Cashfree when its keys are in the .env (CASHFREE_APP_ID / CASHFREE_SECRET_KEY; App ID TEST… = test mode),
  else Razorpay (RAZORPAY_KEY_ID / _SECRET / _WEBHOOK_SECRET; rzp_test_ = test mode). With test keys only the Admin's bill page has the link. A sent bill with money due
  has a signed `/pay/{invoice}` link (no login): on the Customer's Home + bill, the Admin's bill page, the WhatsApp PDF caption. Order = amount due;
  Own UPI ID (`BANK_UPI_ID`, free) comes first on `/pay`: UPI ID + Copy + QR, then "Card / netbanking" (gateway, a charge may apply); paid to the own UPI = the Admin adds the receipt.
  "Send on WhatsApp" on an unpaid bill uses `bill_with_payment` (PDF, UPI ID, pay link) once Meta approved it and live keys are on; else `bill_document`.
  Cashfree: order id `wf_{invoice id}_{random}`, its own page opens in the same tab; the return_url and the `/webhooks/cashfree` call (notify_url per order) both go
  through `Cashfree::record()`. Live needs the domain whitelisted in Cashfree (Developers > Whitelisting).
  Razorpay: Checkout's answer and the `payment.captured` webhook both go through `record()`, which asks Razorpay and saves one receipt (`gateway_ref`).
  Card fee (Razorpay "Customer pays the fee") is on top and never counted. The account is shared with Youropd: only orders with notes.app = workflow count.
- Daily tasks (Team > Daily tasks, Admin only; `App\Support\DailyTasks`): the Admin gives an active SMM tasks (own text or the ready list,
  "each brand" ones once per ticked brand) that repeat every day but Sunday from the day they are made. The SMM ticks them on Home
  ("Today's checklist", optional note; Undo the same day; only today can be ticked); a past working day not ticked = Missed (shown on Home
  and the Admin page, with the month's %). `daily-tasks:missed` at 09:30 tells the Admin the last working day's misses. Delete is soft.
- Assets per brand = 3 folders: Brand files (uploads; All / Photos / Videos tabs inside), Published videos, Published photos (the final version's files of Published posts,
  read from the posts, newest first, month filter, Download + Open post; reel covers left out). The Customer sees their own brand's.
- Assets grid: videos show a picture and load only on Play (`x-video-tile`, `resources/js/video-tile.js`); no ffmpeg on the host, so the first
  browser that shows a video without a picture takes a frame (one video at a time) and saves it (`thumb_path`); a reel's cover is used when it has one.
- Storage (Cloudflare R2 + Backblaze B2, `App\Support\FileStore` + `StorageRules`): uploads are saved on the server as before;
  `storage:offload` (every minute, ~45 s per run, last in `routes/console.php`) moves each file to where it belongs (`disk` column = local / r2 / b2):
  Customer uploads not pinned → R2 (10 min after upload), deleted 60 days after upload (`delete_after`; the Customer + brand team told
  15 days before, never deleted without that notice); team uploads (logo, brand kit, library) and pinned files → B2, kept for good;
  a Published post's final files → R2 a day after `contents.published_at`, never deleted; old versions (V1, V2…) go 7 days after Published;
  posts still being worked on stay on the server. A cloud without keys in the `.env` = those files stay on the server. Cloud files open
  through a 3-hour signed link. One failed move pauses that cloud's moves for 15 minutes. `storage:cleanup` at 03:45 (+ Admin bell when
  a cloud passes 8.5 GB, weekly). Settings > Storage (Admin): each place's size, files per place, what moves or goes next.
- Assets: views Large / Medium / List (kept per browser, `.files-grid` in app.css) and sort (Newest, Name; Biggest only for Brand files).
- Assets: "Select" (Brand files and both Published folders) ticks several files of the page: Download (one ZIP, max 300 MB together; one file = the file itself),
  and for Brand files Pin, put under a post, Delete, each only for the files that person may change (the rest are left out and counted).
- Assets: "Rename" on each file (uploader, Admin or any team member of the brand; a Customer only their own files); the extension stays.
- Public forms (no login): `/enquiry` → Leads (Clients permission; "Won" makes the client);
  `/onboarding/{token}` per client → client brief (Clients or Calendars permission). Never ask for passwords.

- Facebook / Instagram (Admin > Facebook / IG): Admin connects Facebook once (Meta app 1652918339673007,
  Standard access = only people with a role on the app); each client is linked to a Page. Approved content
  gets "Publish to Facebook + Instagram"; `meta:publish` (every minute) posts it and marks it Published.
  An Instagram container in ERROR (e.g. Meta's "Media upload has failed" 2207076) is made again 5 min later, 3 containers in all
  Reels: tries 1-2 send the video bytes to Instagram (resumable upload, no link to fetch; try 2 without the cover),
  try 3 gives Instagram Facebook's processed copy as a link (helps phone videos such as HEVC .mov).
  A reel whose upload itself fails (e.g. "Request processing failed") also moves on to the next try, not Failed at once.
- `meta:sync` (every 10 min): comments on our posts → Comments inbox (SMM replies as the page; filters To reply / Replied /
  Ignored / All, client, platform; "Ignore" + Undo for spam; Reviews have Ignore + Undo too, which cancels a scheduled auto reply); lead-form
  leads → Meta leads (grouped by client; the Customer sees only their own). Needs META_CONFIG_ID with
  comment, lead and insights permissions (config "Workflow full + insights").
  Meta leads: remark history (quick buttons + text, optional next follow-up; first remark makes New → Contacted),
  "Repeat" tag (same last-10-digit phone for the same client), search, "Follow-up today" filter (incl. missed),
  CSV export of the filtered list; `leads:followups` at 09:00 notifies brand SMMs + the Customer.
- Reports (Monthly, Posting, Ads, Leads) per brand + month; numbers from Meta are cached 3 hours (`MetaInsights`).
- Sidebar (`Navigation::items` / `sections`): Home, WhatsApp (with the inbox), Chat, then sections with an icon, each folds away (kept per browser; the one with the open page
  starts open; a closed one shows its count): Sales (Dashboard, Leads, Follow-ups, Email, Documents), Clients (Clients, Reports), Content, Marketing (Social Media: Comments,
  Meta leads, Reviews, GBP Posts, Review QR · Meta Ads: Ads, Audiences, Pixel), Team (Admin: Attendance, Daily tasks; Leaderboard is in no menu, Home's "My points" card opens it), Accounts, Settings (Users, Roles, connections…). Only pages the role may open; no links to
  pages not built yet. The Customer keeps its own menu (Content + Social media). Phone bar: Admin / Ops Home, Approvals, WhatsApp, Chat, More.
- Meta ads: Ads (optional saved audience; optional A/B test = 2 ad sets at half budget + Meta split test), Audiences
  (Page/IG engagers, website visitors, customer list hashed SHA-256, lookalike), Pixel (one per client, website code, custom conversions).

- Google Business (Admin > Google Business): Admin connects Google once (Cloud project megatechzy-workflow,
  scope business.manage, redirect `/google/callback`); each GBP location is linked to one client there.
- Reviews (Social media > Reviews, `gbp:reviews` every 15 min, `gbp:replies` every minute): 4–5 stars → template
  auto reply after 10–30 min (client's auto reply on), 3 stars → template draft to approve, 1–2 stars → no reply,
  Admin / Ops / brand SMMs alerted. First sync of a location only imports old reviews. Templates (Admin > Review
  templates) per client + a default set copied to new clients; the last 3 used on a location are not repeated.
  Healthcare clients (Clients > Edit): replies never use the reviewer's name. Auto replies stay template-only; "Write with AI"
  (Groq) only fills one review's reply box, and the team posts it. Reply languages (several ticked):
  reply in the review's own language among them, else the first ticked (`ReviewTemplates::languageFor`).
- GBP Posts (Social media > GBP Posts, no approval, one post at a time): update / offer / event, 1 image, `gbp:posts`
  (every minute) publishes due posts. Try 1 gives Google our signed image link; tries 2–3 upload the bytes as a
  location photo (host firewall blocks some crawlers; `GBP_POST_MEDIA=upload` always uploads). After 3 fails: Failed + alert.
  An approved single-image Post (Approved / Scheduled / Published) has "Post to Google Business" on its page: own Google
  caption (pre-filled without hashtags; "Generate with AI (Google)" writes a local-search one), the first image copied, CTA, now or later.
- Review QR (Social media > Review QR; the Customer sees their own): Google's `newReviewUri` of the location (saved by
  Refresh locations), printable QR + WhatsApp / copy link.
- Reports > Google: profile views (Search / Maps), calls, directions, website clicks from the Business Profile Performance
  API (must be enabled in the Cloud project; cached 3 hours, Google is 2–3 days late) + the month's reviews and GBP posts.

- WhatsApp (top-level "WhatsApp", permission "WhatsApp inbox": Ops Manager by default, others via Users > Edit): the Mega Techzy
  number in coexistence (WhatsApp Business app + Cloud API on one number; phone + up to 4 WhatsApp Web stay in use). System user
  token + WABA / phone IDs + webhook verify token only in the `.env` (no Embedded Signup). Webhook `/webhooks/whatsapp` (signed with
  META_APP_SECRET) takes messages, statuses, smb_message_echoes (sent from phone/Web, shown as "WhatsApp app / Web"), history and
  smb_app_state_sync (phone's contact names). Free text / PDF / photo only within 24 h of the customer's last message; otherwise
  (and for "New WhatsApp" to a number) an approved template, + PDF/photo when its header has one. "WhatsApp Web" button opens the
  chat in a scanned browser. One push per waiting chat to everyone with the permission. Settings > WhatsApp: "Connect webhook" (+ one-time history sync).
  Personal contacts hidden: a number from the phone's contacts sync (`is_phone_contact`) shows in the inbox, search, badge and alerts only
  when it is in the CRM (lead, Meta lead or client phone, last 10 digits; `WhatsAppChat::visible`); unknown numbers always show. "New WhatsApp" to it makes it a business chat.
  Settings > WhatsApp: cards (number, spend, messages, templates), "Needs attention" (only when something is wrong), tabs Overview (spend) / Templates (status filter, search) / Setup (webhook, link a number).
  Inbox (`whatsapp/inbox`, like WhatsApp Web): chat list (All / Unread / 24h open, Client or Lead tag, refreshes itself) | chat (Enter sends on a computer) | details
  (client + unpaid bills for the Admin, or the lead's stage and follow-up). Phone: the list, then the chat full screen. `WhatsAppChat::people` finds the client / lead.
  Auto menu (`WhatsAppAutoMenu`, Settings > WhatsApp > Auto menu, off until the Admin turns it on; no AI): a new number's first message ever (not a client, lead or phone contact) gets a greeting
  with up to 3 buttons, a tapped button its own answer; the chat stays unread and in "Needs reply".
  Tools in the chat (`WhatsAppToolsController`): Quick replies (Admin writes them in Settings > WhatsApp; button or "/", `{name}`), "Needs reply" (`waiting_since`: first
  unanswered client message, longest first; a person's reply from the app, phone or Web clears it, the app's own messages do not; "No reply needed"), "Add as lead" (people with the CRM, not the
  Ops Manager; channel WhatsApp, automatic or chosen person), note + follow-up on the lead, "Who handles this chat" (not for Sales Executives; only people who may see the chat; then only they get
  its alerts; "Mine"), Send an unpaid bill (Admin; its signed link, outside 24 h `bill_ready`), Sales documents (file, or the 7-day link for videos / big files), photo full size, voice and video play
  in the chat, search also in the messages (opens at the found one). "Write with AI" (draft only, Groq) is off until `WHATSAPP_AI_DRAFTS=true` (owner turns it on later).
  Templates are made in Settings > WhatsApp (sent to Meta for review, status + reject reason shown, Delete; "Add the app's ready templates").
  The app's own sends (`WhatsAppSend`, templates `WhatsAppTemplates::ready`, worded as Utility): welcome to a new website / hand-added lead
  (not a duplicate; after the response), "Send reminder" on a follow-up still ahead (lead page + Follow-ups), "Send on WhatsApp" on an
  invoice / receipt (the browser's PDF to the client's phone: a plain PDF inside 24 h, else the bill template). The lead's WhatsApp button
  opens the app's chat for people with the inbox (others: wa.me). A template not approved yet = nothing auto-sent.
  Clients' own WhatsApp (`App\Support\ClientWhatsApp`, table `client_messages`, `whatsapp:clients` every minute, to Clients > Edit phone, never
  22:00–09:00, not internal brands; a template not approved = skipped, not kept; unsent after 48 h = skipped): new bill (on Send; signed `/bill/{id}`
  link, no login: PDF, UPI QR, Pay online), payment received (signed `/receipt/{id}`), post Published (Instagram permalink, else Facebook link),
  files to be deleted (with the 15-day notice), onboarding form (new client), monthly report on the 5th (app link, clients with a Customer login),
  from 10 am (not Sunday): posts / calendar waiting for the Customer and "Video later" Reels (each every 3 days, owner's rule;
  no WhatsApp for approved Reels without a video: those are only on Home). Templates in the ready list.
  Settings > WhatsApp "Spend" (`WhatsAppSpend`): this + last month from Meta's `pricing_analytics` (paid / free per category, before GST,
  1–2 days late, cached 3 h) and this month's automatic client messages per client (~₹ = count × the month's Utility price per message).
  A number that is Offline in WhatsApp Manager (#133010 "Account not registered") is linked with "Link WhatsApp Business app number"
  (Embedded Signup, `featureType` whatsapp_business_app_onboarding, config `WHATSAPP_SIGNUP_CONFIG_ID`; Meta allows it only for a Tech Provider app):
  the code's business token subscribes the account and asks for contacts + history at once; the page then says which WABA / phone IDs go in the `.env`.
  The Meta app must be Published (it is since 2026-11-26), or Meta sends no real webhooks.

## Next up

Phase 2: monthly checklist for non-post services (GBP posts, reports, strategy calls).
