# Vakaro ke liye WhatsApp templates kaise banayein

Yeh guide `connect.theaditech.com` ke WhatsApp Template form ke liye hai. Neeche har template ke liye bataya hai ki form mein kya bharna hai.

## Pehle yeh samjhein: Template name

Website ka rule hai: **sirf lowercase letters (`a-z`), numbers (`0-9`) aur underscore (`_`) allowed hain. Space, hyphen, capital letters ya doosre symbols nahi.**

`vakaro_login_otp` valid hai, kyunki ismein sirf lowercase letters aur underscores hain. Yeh ek suggested naam hai—koi fixed system name nahi. Har template ka naam alag rakhein aur baad mein code/config mein bhi approved template ka yahi exact naam use hoga.

## Login OTP template

Yeh Customer Portal aur Ecommerce login, dono ke OTP ke liye hai.

1. **WhatsApp → WhatsApp Templates** kholein.
2. **Authentication WhatsApp template** button par click karein. Agar aap regular form par hain aur Category dropdown mein **Authentication** dikh raha hai, to woh select karein. **Marketing** select na karein.
3. **Template name:** `vakaro_login_otp`
4. **Language:** `English`
5. Authentication form mein OTP code ke liye jo placeholder/button option diya ho, uska use karein. Agar OTP/copy-code button ya expiry ka option aaye, configure karein. Screenshot wale regular form ke Quick Reply, URL aur Phone buttons OTP button nahi hain.
6. Message/body mein yeh text use karein:

   `Your Vakaro verification code is [OTP]. It expires in 5 minutes. Do not share it with anyone.`

   `[OTP]` ko website ke **Add placeholder** / OTP placeholder control se insert karein—literal `[OTP]` text mat chhodein.
7. Footer optional hai; `Vakaro POS` likh sakte hain.
8. Submit/save karein. Status **Approved** hone ke baad hi template bheja ja sakta hai.

**Agar Authentication template option ya OTP placeholder nahi mil raha:** is template ko Utility/Marketing mein bana kar OTP bhejne ki koshish na karein. The Adi Tech se poochhein ki Authentication template ka sahi form/OTP payload kya hai.

## Delivery OTP template

> Naye aur poore steps (body text, sample values, reject hone par kya karein) **`wp.md`** mein hain. Wahi follow karein.

Yeh customer ko tab jayega jab online order delivery ke liye niklega.

1. **WhatsApp → WhatsApp Templates → Add new whatsapp template** kholein.
2. Form mein yeh values bharein:
   - **Template name:** `vakaro_delivery_otp`
   - **Category:** `Utility`
   - **Language:** `English`
   - **Template type / Header:** `None`
3. **Message** box mein text aur placeholders is order mein daalein. Har placeholder ke liye cursor sahi jagah par rakh kar **Add placeholder** dabayein:
   - Type `Order ` → **Add placeholder** (yeh `[1]` hai)
   - Type ` is out for delivery. Share delivery OTP ` → **Add placeholder** (yeh `[2]` hai)
   - Type ` only after receiving your order. Cash due: ` → **Add placeholder** (yeh `[3]` hai)
   - Type `.` ke saath message khatam karein.

   - `[1]` = Order number
   - `[2]` = 4-digit delivery OTP
   - `[3]` = COD amount; prepaid order ke liye `-`

   `[1]`, `[2]`, `[3]` samjhane ke labels hain. Inhe khud type na karein; **Add placeholder** button actual numbered placeholder dalega.
4. **Footer** optional: `Vakaro POS`
5. **Buttons:** khaali chhodein.
6. **Message validity period:** default rehne dein.
7. Save/submit karke **Approved** status ka wait karein.

Agar panel blank `-` value accept nahi karta, The Adi Tech se confirm karein ki prepaid aur COD orders ke liye alag templates chahiye ya nahi.

## Admin approval OTP template

> **Ab zaroorat nahi:** admin approval OTP ab `vakaro_login_otp` (Authentication) se jata hai. Yeh section sirf reference ke liye hai.

Yeh manager ke sales return ya purchase-bill edit approval request par store admin ko jayega.

1. **Add new whatsapp template** kholein.
2. Form mein:
   - **Template name:** `vakaro_approval_otp`
   - **Category:** `Utility`
   - **Language:** `English`
   - **Template type / Header:** `None`
3. **Message** box mein yeh sequence use karein. Har placeholder ke liye **Add placeholder** dabayein:
   - Type `Vakaro approval code: ` → placeholder `[1]`
   - Type `. It approves ` → placeholder `[2]`
   - Type ` ` (space) → placeholder `[3]`
   - Type `, requested by ` → placeholder `[4]`
   - Type `. Valid for 10 minutes. Share it only if you approve this request.`

   - `[1]` = 6-digit OTP
   - `[2]` = `sales return` ya `purchase bill edit`
   - `[3]` = Bill number
   - `[4]` = Request karne wale staff ka naam

   Bracket wale labels ko khud type na karein; button se actual placeholders insert karein.

4. **Footer** optional: `Vakaro POS`
5. **Buttons:** khaali chhodein.
6. Save/submit karke **Approved** status ka wait karein.

Agar provider OTP-containing approval message ko Utility category mein approve na kare, unse sahi category aur format confirm karein—Marketing mein submit na karein.

## Store band hone ke baad daily sales report template

Yeh report configured closing time aane par active report recipients ko bheji jaati hai. Backend mein yeh WhatsApp path pehle se hai, lekin abhi live sending configured nahi hai.

1. **Add new whatsapp template** kholein.
2. Form mein:
   - **Template name:** `vakaro_daily_sales_report`
   - **Category:** `Utility`
   - **Language:** `English`
   - **Template type / Header:** `None`
3. **Message** box mein neeche wala layout paste karein. Agar panel mein `{{1}}` jaise placeholders manually paste karne par accept na hon, unki jagah **Add placeholder** button se 1 se 10 tak placeholders insert karein.

   ```text
   📊 Vakaro Daily Sales Report
   🏪 Store: {{1}}
   📅 Date: {{2}}

   💰 SALES SUMMARY
   Sales: {{3}}
   Bills: {{4}}
   Profit: {{5}}

   💳 COLLECTIONS
   Cash: {{6}}
   UPI / Card / Online: {{7}}
   Credit given: {{8}}

   📌 OTHER
   Expenses: {{9}}
   Returns: {{10}}
   ```

   - `[1]` = Store/branch name
   - `[2]` = Report date
   - `[3]` = Total sales
   - `[4]` = Bill count
   - `[5]` = Profit, ya `-` agar recipient ko profit dikhana allowed nahi hai
   - `[6]` = Cash collection
   - `[7]` = UPI/card/online collection
   - `[8]` = Credit given
   - `[9]` = Expenses
   - `[10]` = Returns

   **Zaroori:** variables ka order na badlein.
4. **Footer:** `Vakaro POS` (body mein brand pehle se repeat na karein).
5. **Buttons:** khaali chhodein.
6. Body ke neeche **Sample content** mein har placeholder ke liye ek example value bharein. Yeh sirf approval/preview ke liye examples hain; customer ko actual report values milengi:

   | Sample content field | Example value |
   | --- | --- |
   | Body `{{1}}` | Vakaro Main Store - Jaipur |
   | Body `{{2}}` | 17 Dec 2026 |
   | Body `{{3}}` | ₹25,450 |
   | Body `{{4}}` | 38 |
   | Body `{{5}}` | ₹4,250 |
   | Body `{{6}}` | ₹15,000 |
   | Body `{{7}}` | ₹7,500 |
   | Body `{{8}}` | ₹1,200 |
   | Body `{{9}}` | ₹2,500 |
   | Body `{{10}}` | ₹300 |

   Sample content bharne se preview mein `{{1}}`, `{{2}}` ki jagah example values dikhengi. Aap chaahein to title aur section headings ko select karke form ke **B** button se bold kar sakte hain.
7. Save/submit karke **Approved** status ka wait karein. Confirm karein ki provider 10 placeholders allow karta hai.

## WhatsApp wiring ke liye kya chahiye

Template approve hona zaroori hai, lekin usse app khud message nahi bhejti. Wiring ke liye yeh details chahiye:

1. **The Adi Tech API details**
   - Send-message API URL/documentation
   - API authentication ka tareeqa: Bearer token ya kaunsa header
   - Sender/phone-number ID ki zaroorat hai ya nahi
   - Template bhejne ka sample request aur successful/failed response
   - Authentication OTP code/button bhejne ka sample request
2. **Chaar approved templates**
   - Exact template name, category aur language
   - Har template ka approved placeholder order
   - Login Authentication template ka OTP parameter/button format
3. **Sending requirements**
   - Test recipient number, WhatsApp opt-in ke saath
   - Number format/country code ki confirmation
   - Confirmation ki WhatsApp failure par sirf error dikhana hai ya TextBee fallback chahiye. Abhi requested behavior WhatsApp hai; fallback apne aap enable nahi hoga.

API token ko sirf backend `.env` mein rakhein—Git mein commit ya chat mein paste na karein. Token ki jagah The Adi Tech se docs/sample request lete waqt secrets redact karein.

## Code mein kya wire hoga

Details milne ke baad implementation mein:

1. WhatsApp sender ko The Adi Tech ke exact API request format ke mutabik configure karna.
2. `.env` se API URL, token/auth style, sender ID (agar chahiye), aur chaar template names/languages read karna. `.env` keys tabhi add/use honge jab code mein unki config bana di jayegi.
3. TextBee calls ko replace karna:
   - Customer Portal + Ecommerce login → login OTP template
   - Order out for delivery/resend → delivery OTP template
   - Manager approval request → admin approval OTP template
   - Configured store closing time/manual send → daily sales report template
4. Har flow ke actual OTP/order/report values ko approved template ke placeholder order mein bhejna.
5. Provider success/failure ko check karke existing API response/logs mein sahi result dikhana.
6. Har flow ko test number par test karna; phir hi live messages enable karna.

## Abhi code ki sthiti

- Customer Portal, Ecommerce login aur admin approval OTP pehle WhatsApp `vakaro_login_otp` se jaate hain. WhatsApp fail ho to TextBee SMS jata hai.
- Delivery OTP pehle WhatsApp `vakaro_delivery_otp` se jata hai. Jab tak yeh template approve nahi hota, SMS se jata hai.
- Resend (dobara OTP) mein pehle SMS jata hai, phir WhatsApp.
- WhatsApp sirf tab use hota hai jab `.env` mein `WHATSAPP_DRIVER=http` aur `WHATSAPP_API_URL` set ho.
- Daily report WhatsApp se bhejna abhi baaki hai (agla step). Report PDF ke roop mein jayegi, naya template `vakaro_daily_report_pdf` (Document header) banana hai. Steps `wp.md` mein hain.
- Poori detail: `wp.md`.
