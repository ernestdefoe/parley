# Threat model: Parley (ernestdefoe/parley)

## What this project does
Parley is a Flarum 2 chat extension. It has an online list, a messenger page at /parley, docked chat windows, direct conversations, group conversations (three or more people, with a name and photo), and public rooms that admins create, optionally tied to a tag. Members send text, pictures, videos, voice notes and files. They can react, edit, delete, pin and forward messages, report a message to staff, follow or block people, and search their messages. First messages from strangers can wait in a "Requests" box, depending on the recipient's "who can message me" setting.

Messages and files are stored in Parley's own tables (parley_conversations, parley_participants, parley_messages, and so on) and on a private disk (src/UploadsDisk.php, storage/parley). With flarum/realtime enabled, events are pushed through Pusher to each recipient's `private-user=<id>` channel (src/Broadcaster.php, src/Job/PushRealtime.php). Parley does not fetch link previews: links in a message are turned into anchors in the browser (js/src/forum/util.ts) and nothing is requested server-side.

## Where untrusted input enters
- The JSON API routes in extend.php under /api/parley/* (src/Api):
  - heartbeat and leave
  - rooms, and admin/rooms (admin only, RoomsController)
  - conversations, conversations/{id}, /messages, /files, /details, /{read|typing|hide|mute|accept|settings}
  - groups: create, rename, photo, members add and remove
  - messages/{id}: edit, delete, react, pin, forward, report
  - files/{id}, search, people, people/{id}/{follow|block}, reports and reports/{id}/resolve
- **Who reads which conversation.** src/Conversations.php `canSee()` is the rule. A direct or group conversation is visible only to its participants (parley_participants). A room is visible to whoever src/Rooms.php `canView()` allows: Parley permission, not archived, and the room's tag visible to the actor (src/Tags/TagVisibility.php). Rooms owned by another extension (RoomRegistry) ask that owner. Every read path must go through this: show, messages, details, files, search, forward, pin, react and report.
- **Who may message whom.** src/Gate.php `refusal()` and `refusals()` check: Parley permission, confirmed email, suspension, blocks either way, and the target's `parleyWhoCanMessage` preference. Adding someone to a group goes through the same checks (src/Groups.php).
- **Uploads**, handled by src/Images.php `keep()`. The type is sniffed from the bytes. Only listed image, video, audio and file types are kept, under random names of the form yyyy/mm/<hex>.<ext>. JPEG and PNG images are re-encoded to drop location data. src/Api/ImageController.php serves files only after `canSee()`, with nosniff, `Content-Security-Policy: default-src 'none'; sandbox`, and `attachment` for files. Group photos (src/GroupPhotos.php) and room logos (src/RoomImages.php, SVG refused) are redrawn and stored on the public assets disk.
- **Message text and metadata**: bodies, file names, group names, room names, report reasons and reaction emoji. Bodies are plain text, rendered by Mithril (escaped) with http(s) links turned into anchors that carry `rel="nofollow ugc noopener"`. Any server or client path that renders a body, name or file name as HTML is in scope.
- **Search** (src/Search.php) uses LIKE with escaped wildcards. It is scoped first to conversations the searcher is in, plus rooms they joined and can still see.
- **Realtime payloads.** Message content is pushed only to the private channels of people allowed to see it. The public channel gets only an event name and a timestamp (`toEveryone()`).
- **Presence.** The online list must respect "Appear offline", blocks and the hide-from-list permission (src/PresenceStore.php, src/OnlineList.php).
- Console commands (parley:import-ramon, parley:import-group-messages, parley:prune-presence) are run by the server owner and are trusted.

## Trust boundaries
- Guest → member (ernestdefoe-parley.use, Members by default) → moderator (ernestdefoe-parley.moderate, Mods by default) → administrator. These defaults are set in migrations/2026_10_02_000009_add_parley_permissions.php. Guests and suspended users cannot chat.
- Participants of a direct or group conversation, and no one else, read it. Moderators do NOT get general read access to private conversations. They see only what a report carries: the reported message and the five before it (src/Reports.php). Only a participant can report, and not their own message.
- Moderators may message anyone, past the recipient's preference (but not past blocks). Only admins manage rooms.
- In a group, the creator (owner) alone removes others. Any member may rename it, change its photo, add people or leave.
- Administrators are fully trusted.

## Components that matter most / least
- Most: src/Conversations.php, src/Rooms.php, src/Gate.php, src/Groups.php, src/Api/ImageController.php, src/Images.php, src/Search.php, src/MessageActions.php (forward, pin), src/Reports.php, src/Broadcaster.php and src/MessagePayloads.php (what is pushed and to whom), and the JS that renders message bodies (MessageList.tsx, util.ts).
- Less: presence pruning, unread counts (src/Counts.php), notification wording, emoji picker, the admin room ordering UI.
- Out of scope: bugs in Flarum core, flarum/realtime, Pusher or flarum/tags themselves, Parley Calls (a separate premium repo), and attacks that need shell access.

## How to exercise it
- `ext-test` runs the integration suite offline on SQLite. It covers tests/integration/api (ParleyTest, Parley2Test, HardeningTest, RoomAudienceTest, RoomsUploadsAndPushesTest, SearchTest, StorageAndUpkeepTest, TagRoomsTest), tests/integration/console (the two import commands) and tests/integration/extension (PurgeTest).
- `forum-start` serves a Flarum 2 forum with Parley enabled at http://127.0.0.1:8080/. Accounts: admin (administrator), mod (Mods group), alice and bob (members), password "password", and a discussion by alice. There is no network during the scan and mail goes to the log; realtime is not configured, so check what would be pushed by reading Broadcaster callers. A useful setup: alice opens a conversation with admin and sends a file, then bob tries /api/parley/conversations/{id}, /details, /files/{message id}, search, react, pin, forward and report on it.

## How we rate severity
- Critical: a guest or member reading other members' private conversations or files at scale (an IDOR across conversation or message ids, or search leaking other conversations). Code execution from an upload. Admin takeover.
- High: stored XSS from a message body, file name, group name or room name that runs for other users. Reading or acting on (react, pin, forward, delete) a single private conversation or file you are not in. Message content pushed to a channel of someone who may not see it. Reading a room whose tag is hidden from you. Messaging past a block. Path traversal on the Parley disk.
- Medium: admin-only stored XSS (room names, logos). Moderators seeing more than a report carries. Presence leaks that defeat "Appear offline" or a block. CSRF on low-impact actions (follow, mute, typing). Learning that a conversation id exists.
- Low: denial of service through uploads within the admin's size limits, or message floods that RateLimit already caps. Hardening with no demonstrated exploit.

## Anything to leave alone
- Under the default "Everyone" setting, strangers may write to a member. Their message waits in Requests, by design.
- Staff reaching members whose setting is "Nobody" is intentional.
- People added to a group join an existing conversation as the owner and members intended. Parley has no server-side link previews, so there is no link-preview SSRF to find.
