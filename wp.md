# WhatsApp templates: kya bana hai, kya banana hai

Panel: `connect.theaditech.com` → **WhatsApp → WhatsApp Templates**

| Template | Kiske liye | Category | Status | Code mein |
| --- | --- | --- | --- | --- |
| `vakaro_login_otp` | Customer portal login, online store login, admin approval OTP | Authentication | ✅ Approved | ✅ Lag gaya |
| `vakaro_delivery_otp` | Delivery confirm OTP (order out for delivery) | Utility | ❌ Banana hai (Step 1) | ✅ Lag gaya, approve hote hi chalega |
| `vakaro_daily_report_pdf` | Roz ki sales report (PDF + chhota message) | Utility | ❌ Banana hai (Step 2) | ⏳ Agla step |
| `vakaro_daily_sales_report` | Purani text wali report (backup) | Utility | ✅ Approved | Use nahi ho raha |

---

## OTP ab kaise jata hai (code mein kya hua)

- **Pehle WhatsApp** jata hai. WhatsApp fail ho to **apne aap SMS (TextBee)** chala jata hai.
  WhatsApp fail hone ke kaaran: balance khatam, template approve nahi hua, ya number galat hai.
- **Resend (dobara OTP maangna):** is baar **pehle SMS** jata hai, aur SMS fail ho to WhatsApp.
  Kaaran: agar customer ka number WhatsApp par nahi hai, to WhatsApp message "accept" to kar leta hai par pahunchata nahi. Dobara maangne par SMS pakka pahunchega.
- **Response mein `channel`** aata hai (`whatsapp` ya `sms`). Message bhi badal gaya hai, jaise "OTP sent on WhatsApp." ya "OTP sent by SMS."
- **Admin approval OTP** bhi ab `vakaro_login_otp` se jata hai, isliye `vakaro_approval_otp` banane ki zaroorat nahi.
  Dhyan rahe: WhatsApp message mein sirf code hota hai. Kaunsa bill aur kisne maanga, yeh POS screen par dikhta hai. SMS fallback mein poori detail jaati hai.
- **Delivery OTP:** `vakaro_delivery_otp` approve hone tak WhatsApp use mana karega aur OTP SMS se jayega. Approve hote hi bina kisi code change ke WhatsApp se jaane lagega.

### Server `.env` mein kya hona chahiye

Yeh pehle se hona chahiye (WhatsApp test ke time set kiya tha):

```
WHATSAPP_DRIVER=http
WHATSAPP_API_URL=https://partnersv1.pinbot.ai/v3/{phone_id}/messages
WHATSAPP_API_KEY=...        (sirf server .env mein, kabhi chat ya Git mein nahi)
WHATSAPP_PHONE_ID=...
WHATSAPP_WABA_ID=...
```

Naye keys **optional** hain. Default values pehle se code mein hain, to kuch add karne ki zaroorat nahi:

```
WHATSAPP_LOGIN_OTP_TEMPLATE=vakaro_login_otp
WHATSAPP_DELIVERY_OTP_TEMPLATE=vakaro_delivery_otp
WHATSAPP_OTP_TIMEOUT=8        (WhatsApp ka itne second wait, phir SMS)
WHATSAPP_OTP_ENABLED=true     (false = sab OTP sirf SMS se)
```

- `WHATSAPP_DRIVER` agar `log` hai to WhatsApp OTP kabhi nahi jayega, sirf SMS jayega.
- Kisi ek OTP ko sirf SMS par rakhna ho to uska template naam khaali kar do, jaise `WHATSAPP_DELIVERY_OTP_TEMPLATE=`.
- `.env` badalne ke baad server par `php artisan config:clear` chalao (ya agar cache use karte ho to `php artisan config:cache`).

---

## Step 1: Delivery confirm template `vakaro_delivery_otp` banao

Yeh customer ko tab jayega jab online order delivery ke liye nikle. Delivery wala yahi OTP daalega tabhi order "delivered" hoga.

### Form bharo

1. **WhatsApp → WhatsApp Templates → Add new whatsapp template** kholo.
2. **Template name:** `vakaro_delivery_otp`
   (bilkul yahi naam: chhote letters aur underscore. Naam alag rakha to server `.env` mein `WHATSAPP_DELIVERY_OTP_TEMPLATE=<naya naam>` daalna padega.)
3. **Category:** `Utility`. Marketing nahi chuno.
4. **Language:** `English`. Code `en` bhejta hai. Agar panel "English (US)" / `en_US` hi deta hai to woh chuno aur server `.env` mein `WHATSAPP_DELIVERY_OTP_LANG=en_US` daalo.
5. **Header / Template type:** `None`

### Message (body)

Yeh text likho. Har jagah **Add placeholder** button se placeholder daalo. `{{1}}` khud type mat karo, agar panel manual accept na kare:

```text
Your Vakaro order {{1}} is out for delivery.

Delivery code: {{2}}
Share this code with the delivery person only after you receive your order.

Cash to pay: {{3}}

Thank you for shopping with Vakaro.
```

Aakhri line (`Thank you...`) zaroori hai. Meta body ke end mein placeholder allow nahi karta, isliye `{{3}}` ke baad text hona chahiye.

Placeholders ka **order bilkul yahi rehna chahiye**. Code isi order mein values bhejta hai:

| Placeholder | Kya jata hai | Example |
| --- | --- | --- |
| `{{1}}` | Order number | `VK26111900001` |
| `{{2}}` | 4 digit delivery OTP | `5488` |
| `{{3}}` | COD par cash amount, prepaid par `-` | `Rs 340` ya `-` |

6. **Footer:** `Vakaro POS` (optional)
7. **Buttons:** koi nahi. Khaali chhodo.
8. **Sample content** (body ke neeche) mein example values bharo:

   | Field | Sample |
   | --- | --- |
   | Body `{{1}}` | `VK26111900001` |
   | Body `{{2}}` | `5488` |
   | Body `{{3}}` | `Rs 340` |

9. **Submit** karo. Status **Approved** hone ka wait karo. Aam taur par yeh kuch minute se 24 ghante tak leta hai.

### Approve hone ke baad check karo

Server ya local par (backend folder mein):

```
php artisan whatsapp:test --templates
```

List mein `vakaro_delivery_otp` ke aage **APPROVED** aur **3 params** dikhna chahiye. Bas, kuch aur nahi karna. Agla delivery OTP apne aap WhatsApp par jayega.

Khud test karna ho to (sirf apne number par):

```
php artisan whatsapp:test --to=<apna 10 digit number> --template=vakaro_delivery_otp --lang=en --param=VK26111900001 --param=5488 --param="Rs 340"
```

Pehle `--dry-run` laga kar chalao. Usse sirf request dikhegi aur message nahi jayega.

### Agar Meta ne reject kiya ya category badal di

Meta kabhi kabhi code wale Utility template ko reject kar deta hai, ya use **Authentication** mein badal deta hai. Isiliye text mein "OTP" ki jagah "Delivery code" likha hai.

- **Rejected:** reason padho. Text thoda badal kar (jaise "Delivery PIN") naye naam se dobara submit karo, jaise `vakaro_delivery_code`. Phir server `.env` mein `WHATSAPP_DELIVERY_OTP_TEMPLATE=vakaro_delivery_code` daal do.
- **Category Authentication mein badal gayi:** Authentication template mein order number aur cash nahi aa sakte. Us case mein mujhe batao. Delivery OTP ko `vakaro_login_otp` jaisa (sirf code) bhejne ka chhota code change karna padega.
- Jab tak yeh sab hota hai, **delivery OTP SMS se jata rahega**. Kuch band nahi hoga.

---

## Step 2: Daily sales report PDF template `vakaro_daily_report_pdf` banao

Roz ki report ab **PDF document** ke roop mein jayegi. Message ke upar PDF hogi (din bhar ki poori report), aur neeche chhota sa message hoga: store, kis din ki report, kab bani.

WhatsApp par aisa dikhega:

```text
📄 Vakaro_Sales_Report_17-Dec-2026.pdf      ← PDF (tap karke khulegi)
─────────────────────────────────────
Hello, your daily sales report is ready.

🏪 Store: Vakaro Main Store - Jaipur
📅 Report date: 17 Dec 2026
🕘 Generated at: 10:00 PM

Please find the full report attached as a PDF.

Vakaro POS                                  ← footer (halka grey)
```

> Purana `vakaro_daily_sales_report` (sirf text, 10 numbers) approved hai. Use **delete mat karo**. Agar kabhi PDF na ban paye, to woh backup ke kaam aa sakta hai.
> Report bhejne ka code **agle step** mein lagega. Abhi sirf template banana hai.

### Pehle ek sample PDF ready rakho

Approval ke liye Meta ek sample PDF maangta hai. Isme koi bhi report chal jayegi:

- POS mein koi bhi report kholo → Print → **Save as PDF**.
- Naam simple rakho, jaise `sample_sales_report.pdf`.
- Size **5 MB se kam** rakho. Panel isse badi file nahi leta.

Yeh sirf sample hai. Har din asli report ki PDF code khud banayega.

### Form bharo

1. **WhatsApp → WhatsApp Templates → Add new whatsapp template** kholo.
2. **Template name:** `vakaro_daily_report_pdf`
3. **Category:** `Utility`. Marketing nahi.
4. **Language:** `English`
5. **Header / Template type:** `Media` → **`Document`** chuno.
   - **Media type:** `Document`
   - **Media URL:** khaali chhodo.
   - **OR UPLOAD → Choose File:** sample PDF chuno. Sirf `.pdf` chalegi, max 5 MB.
   - Header mein koi text ya placeholder nahi chahiye. PDF hi header hai.

### Message (body)

Yeh text likho. `{{1}}`, `{{2}}`, `{{3}}` ki jagah **Add placeholder** button se placeholder daalo:

```text
Hello, your daily sales report is ready.

🏪 Store: {{1}}
📅 Report date: {{2}}
🕘 Generated at: {{3}}

Please find the full report attached as a PDF.
```

| Placeholder | Kya jayega | Example |
| --- | --- | --- |
| `{{1}}` | Store / branch ka naam | `Vakaro Main Store - Jaipur` |
| `{{2}}` | Kis din ki report hai | `17 Dec 2026` |
| `{{3}}` | Report kab bani (time) | `10:00 PM` |

Placeholders ka **order na badlo**. Code isi order mein values bhejega.

6. **Footer:** `Vakaro POS`
7. **Buttons:** koi nahi. Khaali chhodo.
8. **Sample content:**

   | Field | Sample |
   | --- | --- |
   | Header (document) | `sample_sales_report.pdf` upload |
   | Body `{{1}}` | `Vakaro Main Store - Jaipur` |
   | Body `{{2}}` | `17 Dec 2026` |
   | Body `{{3}}` | `10:00 PM` |

9. **Submit** karo aur **Approved** ka wait karo.

### Approve hone ke baad check karo

```
php artisan whatsapp:test --templates
```

List mein `vakaro_daily_report_pdf` ke aage **APPROVED**, **3 params** aur header mein **DOCUMENT** dikhna chahiye. Yeh check karke mujhe bata dena, phir code lagayenge.

### Rules jo dhyan rakhne hain (Meta)

- Body ke **shuru ya end mein placeholder nahi** hona chahiye. Upar wala text, text se shuru hota hai aur text par khatam hota hai, isliye theek hai.
- Do placeholder **ek ke baad ek** (beech mein text ke bina) nahi hone chahiye.
- Body mein "offer", "discount", "buy now" jaise shabd mat daalo. Aise shabdon se Meta template ko **Marketing** bana deta hai, aur Marketing ka kharcha zyada hai.
- **Rejected** ho to reason padho, text thoda badlo, aur naye naam se dobara submit karo, jaise `vakaro_daily_report_pdf_v2`. Phir naya naam mujhe batao.
- Agar panel mein Header ka **Document** option hi nahi dikhe, to The Adi Tech se poochho. Bina document header ke PDF nahi ja sakti.

### Agla step (code), abhi nahi kiya

Template approve hone ke baad code mein yeh hoga:

1. Har store/branch ki din bhar ki report ki **PDF banegi**: sales, bills, profit, cash/UPI/card, udhaar, kharche, returns, top items.
2. PDF ek **secret link** par rakhi jayegi. WhatsApp PDF ko link se hi uthata hai, isliye link kuch time ke liye public hoga. Naam random hoga, taaki koi guess na kar sake, aur kuch din baad PDF apne aap delete ho jayegi.
3. Closing time par template `vakaro_daily_report_pdf` jayega: header mein PDF, aur body mein store, date aur time.
4. PDF ka naam aisa hoga: `Vakaro_Sales_Report_17-Dec-2026.pdf`.

Server `.env` mein tab yeh lagega (abhi nahi):

```
WHATSAPP_SEND_AS=template
WHATSAPP_TEMPLATE_NAME=vakaro_daily_report_pdf
WHATSAPP_TEMPLATE_LANG=en
```

---

## Kuch galat ho to kaise pata karein

- `php artisan whatsapp:test --check`: API key aur phone ID sahi hai ya nahi.
- `php artisan whatsapp:test --templates`: kaunse templates approved hain.
- `storage/logs/laravel.log` mein `WhatsApp login OTP failed, trying SMS.` / `WhatsApp delivery OTP failed, trying SMS.` dikhe to WhatsApp ne mana kiya aur SMS gaya. `error` mein kaaran likha hota hai, jaise balance khatam ya template not found.
- Panel mein **balance** check karte raho. Balance khatam hone par saare OTP SMS se jayenge.
