# PCNS · কেন্দ্রীয় নোটিফিকেশন ব্যাকএন্ড

**নকশা** [PCNS Technical Design v2.0](file:///home/miraj/Downloads/PCNS_Technical_Documentation_v2_Bangla.pdf) · ২১ ডিসেম্বর ২০২৬  
**সেবা** স্বতন্ত্র Laravel API · **ডেটাবেস** PostgreSQL 17 / `notification_for` · **লোকাল পোর্ট** 8001

[Transport integration ও যাচাইয়ের বর্তমান অবস্থা](TRANSPORT.md)

## লক্ষ্য ও দায়িত্ব

একটি ব্যবসায়িক ঘটনা একবার গ্রহণ করে প্রত্যেক অনুমোদিত ব্যবহারকারীর ইনবক্সে একটি করে বার্তা রাখা। Transport, SCM, Sales, HRM ও Attendance নিজেরাই role, rule, recipient, cooldown ও record দেখার অনুমতি যাচাই করবে। Hub সেই সিদ্ধান্ত বদলাবে না। কোনো প্রজেক্টের ব্যবসায়িক টেবিলে Hub লিখবে না।

```mermaid
flowchart LR
  A[Project transaction] --> B[Project outbox]
  B -->|Signed POST| C[Hub API]
  C -->|Commit before 202| D[(notification_for)]
  D --> E[Worker / reconciler]
  E --> F[User inbox]
  F --> G[Private Reverb signal]
  F --> H[Authenticated polling]
  H --> I[Route registry]
  I --> J[Project canView]
```

## কাজে নামার ক্রম

| ধাপ | কী তৈরি হবে | কীভাবে যাচাই করব |
|---|---|---|
| ১ · ভিত্তি | Laravel 12 অথবা উপযোগী maintained release, আলাদা env, PostgreSQL schema, app, key, user, company mapping ও registry | নতুন DB-তে migration এবং rollback, Transport অক্ষত |
| ২ · গ্রহণ | signed event, version ও scope যাচাই, rate limit, immutable receipt | সঠিক অনুরোধে 202, একই অনুরোধে 200, বদলালে 409, মেয়াদ বা স্বাক্ষর ভুলে 401 |
| ৩ · প্রক্রিয়াকরণ | transaction, queue, পুনঃচেষ্টা, dead letter, audit ও recovery | queue বন্ধেও accepted event থাকবে, পুনরায় চালালে duplicate হবে না |
| ৪ · ইনবক্স | project proxy, cursor, unread, read/read-all, route sync ও resolve | অন্য user, app বা company-এর বার্তা পড়া বা বদলানো যাবে না |
| ৫ · লাইভ আপডেট | স্বল্পমেয়াদি token, private channel, signal এবং polling | ভুল channel বাতিল, signal না পেলেও inbox পাওয়া যাবে |
| ৬ · পরিচালনা | app ও credential নিয়ন্ত্রণ, key rotation, retry, status ও local runbook | revoked key বাতিল, replay audit, sensitive payload লগে নেই |
| ৭ · পাইলট | PDF-এর Transport settlement উদাহরণ দিয়ে চুক্তি পরীক্ষা | দুই প্রাপকের inbox, বাংলা ও ইংরেজি বার্তা, route বদলের পর পুরনো লিংক |

## ডেটা ও চুক্তি

- PDF পৃষ্ঠা ৭ ও ১৬ অনুযায়ী `/api/v1`। Event-এর HMAC ইনপুট Unix timestamp, একটি ডট ও হুবহু request body। সময়ের ব্যবধান সর্বোচ্চ ৩০০ সেকেন্ড।
- পৃষ্ঠা ১৪ অনুযায়ী event-এর অনন্য পরিচয় app ও UUID। Inbox-এ event ও user, delivery-তে notification ও channel জোড়া অনন্য। স্থানীয় company ID mapping করে global ID সংরক্ষণ হবে।
- 202 পেতে ডেটাবেসে commit লাগবে। Queue বা WebSocket বন্ধ থাকলেও polling দিয়ে সংরক্ষিত বার্তা পাওয়া যাবে। স্থায়ী ব্যর্থতা পর্যালোচনা করে একই event পুনরায় চালানো হবে।
- Route registry-তে কেবল অনুমোদিত relative pattern থাকবে। ক্লিকের সময় মূল প্রজেক্ট আবার অনুমতি যাচাই করবে।

## রিলিজের আগে

প্রথম কাজ Hub backend। প্রজেক্টের outbox package, rule editor, React bell ও ব্যবহারকারীর গ্রহণযোগ্যতা পরীক্ষা আলাদা integration পর্যায়ে। PDF-এর rollout অনুযায়ী SCM, Sales ও HRM pilot-এর পর Transport ও Attendance। বাস্তব PostgreSQL, Redis/Horizon, Reverb, TLS, backup restore, failover ও peak load পরীক্ষা ছাড়া production rollout নয়। কোনো existing database reset বা production credential ব্যবহার করা হবে না।
