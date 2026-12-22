# Transport ও PCNS একসঙ্গে চালানো

[PDF ভিত্তিক পরিকল্পনা](PLAN.md) · [Hub API](README.md) · [লোকাল স্ক্রিপ্ট](local.sh)

## লোকাল সেটআপ

এই workspace-এ PHP dependencies, React dependencies, local service key এবং Laravel APP_KEY তৈরি আছে। দুই Laravel অ্যাপের **নিজ নিজ** `.env` ফাইলে PostgreSQL-এর সঠিক DB_USERNAME ও DB_PASSWORD থাকতে হবে। PCNS-এর password ফাঁকা রাখা হয়েছে। Transport-এর আগের password যাচাই করা যায়নি।

| সেবা | ঠিকানা | PostgreSQL |
|---|---|---|
| React | http://127.0.0.1:5173 | সরাসরি সংযোগ নেই |
| Transport | http://127.0.0.1:8000/api/v2/pcns | transport_for |
| Hub | http://127.0.0.1:8001/api/v1 | notification_for |

দুই DB-র host 127.0.0.1, port 5432। `transport_for` আগে তৈরি থাকা লাগবে। `notification_for` না থাকলে setup তৈরি করে। PostgreSQL role-এর CREATEDB না থাকলে database owner দিয়ে একবার তৈরি করুন। সেটআপের জন্য Linux, Bash ও setsid লাগবে।

```bash
cd /home/miraj/Projects/Notification/PCNS
bash local.sh setup
bash local.sh start
```

Setup খালি transport_for-এ demo:setup চালায়। আগে থেকে Transport schema থাকলে কেবল PCNS migration চালায়। কোনো database reset করে না। Hub-এ Transport-এর local user ID, active flag, company mapping, credential ও registry যুক্ত হয়। এই import শুধু local demo-র জন্য। অন্য প্রজেক্টের সঙ্গে real global ID mapping যাচাই ছাড়া এটি ব্যবহার করবেন না। নতুন local user/company যোগ করলে Transport directory থেকে `php artisan pcns:link-local` আবার চালান।

Start চালু রাখুন। এটি দুই API, দুই scheduler, একটি Hub queue worker ও Vite চালায়। Ctrl+C দিয়ে একসঙ্গে বন্ধ করতে পারবেন। আগে থেকে web server চালু থাকলে দ্বিতীয়বার start চালাবেন না। শুধু web server চালু থাকলে অন্য terminal-এ workers command চালান; এটি event/route নিবন্ধন করবে, Hub API (৮০০১) না চললে চালু করবে, এবং scheduler ও queue worker চালাবে।

React dev server-কে Hub inbox ব্যবহার করাতে `pphlTransportReact/.env.development.local`-এ `VITE_PCNS_ENABLED=true` থাকতে হবে। মান বদলালে Vite restart করুন। না হলে UI স্থির demo notification দেখাবে।

```bash
cd /home/miraj/Projects/Notification/PCNS
bash local.sh workers
```

## প্রথম বার্তা

লোকাল demo dataset থাকলে আরেকটি terminal থেকে চালান।

```bash
cd /home/miraj/Projects/Notification/PeoplesTransportLaravel
php artisan db:seed --class=PcnsDemoSeeder
```

এটি local `transport_for`-এর সব trip Draft করে, `PCNS-DEMO-1` trip না থাকলে তৈরি করে এবং এর একটি pending settlement যোগ করে। একই command আবার চালালে একই demo record ব্যবহার হয়। নতুন demo database-এ `superadmin@gmail.com` ও `12345678` দিয়ে login করুন। আগে তৈরি user-এর password বদলানো হয় না। এই credentials কেবল local demo-তে রাখুন।

1. ঘণ্টা অথবা [Inbox](http://127.0.0.1:5173/notifications) খুলুন। Reverb connected থাকলে inbox ৪৫ সেকেন্ডে একবার reconcile হয়; socket disconnected থাকলে দ্রুত notification দেখাতে ৫ সেকেন্ডে poll করে। লুকানো browser tab-এ polling থামে; tab দৃশ্যমান হলে সঙ্গে সঙ্গে refresh হয়।
2. বার্তা খুললে পড়ার সময় সংরক্ষণ হয়। Hub registry-র URL যাচাই ও Transport-এর বর্তমান permission check-এর পরে `/expense-settles-index/{id}` খুলবে।
3. [Rules](http://127.0.0.1:5173/notifications/rules) থেকে নতুন disabled draft save করুন। বাংলা ও ইংরেজি উভয় template-এ শুধু `{id}` ও `{trip_id}` ব্যবহার করুন। Settlement ID দিয়ে Preview করুন। প্রাপক ঠিক হলে চালু করে আবার save করুন।
4. Pending rule শুরুতে enabled। Completed-এর জন্য আলাদা rule তৈরি করুন। Reminder ও escalation মিনিটে নির্ধারিত। সময় গণনা settlement তৈরির সময় থেকে। Pending না থাকলে reminder বন্ধ হয়। Escalation পরবর্তী reminder-এর priority critical করে। Message-এ টাকার পরিমাণ বা গোপন তথ্য পাঠাবেন না।
5. Trip cancel notification পেতে role-এ `Trip cancelled` permission চালু থাকতে হবে। Draft trip cancel করলে event transaction-এর সঙ্গে outbox-এ যাবে; `local.sh start`-এর Hub queue worker সেটি `notification_for.notifications`-এ পৌঁছায়।

## অনুমতি ও নির্ভরযোগ্যতা

- Super Admin অথবা `notification.manage` permission-সহ role rules পরিচালনা করতে পারে। সব কোম্পানির rule ও বিদ্যমান critical rule সম্পাদনা Super Admin-এর জন্য। অন্য manager-কে নির্দিষ্ট company বেছে নিতে হবে।
- Approver মানে `exSettle.status` permission অথবা admin। সকল প্রাপকের জন্য active account, `exSettle.read` অথবা admin এবং company access লাগবে। Super Admin ছাড়া company access আসে user_manages_sectors থেকে। Sector filter প্রাপকের assignment পরীক্ষা করে। Transport server-side token-এ স্বাক্ষর করা company_refs পাঠায়। Browser service secret পায় না।
- `PCNS_SANDBOX=true` হলে outbox-এ sandbox row থাকে। বাইরের সেবায় পাঠানো হয় না। 401/403-এ dispatcher pause হয়। Credential ও mapping ঠিক করার পর Transport থেকে `php artisan pcns:dispatch --resume` দিন। 400/409/413/422-এ quarantine হয়। Failed event-এর Hub replay পদ্ধতি README-তে আছে।
- Project route বদলালে Transport-এর Outbox::PATH ও React route আপডেট করে `php artisan pcns:sync-routes` চালান। Local import-ও একই pattern নিবন্ধন করে।
- **Reverb package installed, server চালু করতে process restart লাগবে।** `laravel/reverb` PCNS-এ যোগ হয়েছে; `config/reverb.php`, `config/broadcasting.php`, `routes/channels.php` এবং app credentials তৈরি হয়েছে। Hub ও Transport `.env`-এ local Reverb app key/url প্রস্তুত; socket-token endpoint user/channel/key/url দেয়; React ওই data দিয়ে `ws` (local HTTP) বা `wss` (HTTPS) connect করে। Reverb install command-এর শেষ ধাপে broadcasting driver prompt non-interactive error দিয়েছিল, তবে `BROADCAST_CONNECTION=reverb` `.env`-এ সেট আছে।

  চলমান `local.sh workers` process Ctrl+C দিয়ে বন্ধ করে PCNS directory থেকে আবার চালান:

  ```bash
  cd /home/miraj/Projects/Notification/PCNS
  bash local.sh workers
  ```

  Script port 8080-এ `reverb:start` চালাবে। Notification bell খোলা রেখে trip cancel করুন; `notification_deliveries`-এর `reverb` row `sent` এবং browser DevTools Network → WS-এ connection `101` দেখুন। Connected socket-এ `inbox.changed` পেলেই client inbox reload করবে। Socket না উঠলে console-এ `PCNS Reverb connection ...` warning দেখুন; client retry করবে এবং ততক্ষণ ৫ সেকেন্ডে polling চলবে। নতুন config load না হলে Transport API ও Vite dev server restart করুন। DB-তে notification তৈরি বা outbox `sent` হওয়া একা WebSocket signal পাঠানো প্রমাণ করে না।

- **Reverb package install (নতুন checkout-এ, Composer network access লাগবে):**

  ```bash
  cd /home/miraj/Projects/Notification/PCNS
  composer require laravel/reverb
  php artisan reverb:install
  ```

  Installer-এর broadcasting প্রশ্নে `Yes` দিন; driver প্রশ্নে `Laravel Reverb` বাছুন। Installer শেষে `BROADCAST_CONNECTION=reverb` আছে কি না দেখুন। `.env`-এর `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` মান রাখুন; `REVERB_URL=http://127.0.0.1:8080` দিন। Transport `.env`-এর `PCNS_REVERB_URL=http://127.0.0.1:8080` ও `PCNS_REVERB_KEY` Hub-এর URL/key-এর সঙ্গে মিলতে হবে। Production-এ TLS/WSS, host/origin allowlist ও আলাদা credentials ব্যবহার করুন।
- অন্য environment-এ Transport-এর PCNS_ENABLED, PCNS_SANDBOX, PCNS_URL, PCNS_FRONTEND_ORIGIN, PCNS_KEY_ID ও PCNS_SECRET আলাদাভাবে দিন। HTTPS, production secret rotation, Redis/Horizon ও managed processes deployment-এর দায়িত্ব। Local setup production-এ চালাবেন না।

## পরীক্ষার সীমা

Transport ও Hub-এর PHPUnit, React-এর Vitest ও Vite build চালানো হয়েছে। দুই অ্যাপের test bridge প্রকৃত Laravel HTTP kernel ব্যবহার করে, network socket ব্যবহার করে না। PostgreSQL-এর SQL PGlite-এ যাচাই হয়েছে। Host PostgreSQL-এ live setup, Redis, Horizon, Reverb server ও browser থেকে real login আলাদাভাবে যাচাই করতে হবে।

এই integration trip settlement pending, completed ও overdue নিয়ে কাজ করে। PDF-এর অন্য সম্ভাব্য trigger যেমন trip approval, vehicle fitness, insurance, maintenance ও fuel anomaly এখনো যুক্ত হয়নি। SCM, Sales, HRM ও Attendance-এর producer code এই workspace-এ নেই।
