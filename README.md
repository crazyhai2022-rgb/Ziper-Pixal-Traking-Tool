# Cashfree Payment Form → Meta Conversions API

Chhota PHP app (no Composer, SQLite). Cashfree Payment Form se payment hote hi Meta Pixel ko server se `Purchase` event bhejta hai.

**Zaroorat:** PHP 8.1+ with `curl`, `pdo_sqlite`, `mbstring` (Hostinger shared hosting me hote hain), aur HTTPS.

## Alag-alag website / client (projects)

Dashboard ke upar **+ New project** se har website ya client ke liye alag project banao. Har project ka apna:

- **Webhook URL** (Cashfree me usi client ke form me lagao)
- **Pixel ID, Access Token, Test Event Code, Cashfree Secret Key**
- **Logs** aur duplicate check (ek client ka order ID doosre ko nahi rokta)

Naya client jodne ka tarika: **+ New project** → naam likho → Webhook URL copy karke us client ke Cashfree me lagao → Pixel ID aur Token save karo → **Test Webhook & CAPI** dabao.

Purane (ek project wale) version se update karne par aapka purana setup apne aap **"My first project"** ban jata hai, aur Cashfree me lagaya purana webhook URL chalta rehta hai.

## Payment report

Har project ke dashboard me sabse upar **Payments** dikhta hai:

- **Today / This week / This month** ka total (hafta Monday se shuru)
- **Today, Yesterday, This week, This month, Last month** ya apni **From – To** date
- Din ke hisaab se table
- **Download report (CSV)**: har payment ki list (Excel / Google Sheets me khulti hai)
- **Download day-wise summary**: din ka total

Sirf Cashfree se aayi successful payments ginti hain (test events nahi). Refund aur Cashfree fees ghataye nahi jate. Downloaded file me customer ka naam, email, phone hota hai, ise sambhal kar rakho. "Clear" logs dabane se report nahi mitti.

## Atki payments apne aap dobara bhejna

Koi payment Meta tak na pahunche (status `received` ya `failed`), to agla webhook aane par app use dobara bhejta hai: zyada se zyada 5 baar, har baar thoda ruk kar (turant, 1 ghanta, 6 ghante, 24 ghante, 48 ghante), aur sirf 6 din tak (Meta 7 din se purane events nahi leta). Naya webhook na aaye to dobara koshish bhi nahi hogi.

## Interface

Dashboard (totals, chart, poori payment history, search, download), Settings (naam aur DP, gateway, Meta, test) aur Logs. Har project ke liye 10 avatar me se DP chuno.

## Razorpay

Settings → **Connect payment gateway** → Razorpay chuno. Ek project ek hi gateway leta hai; dono chahiye to do project banao.

Razorpay Dashboard → Accounts & Settings → Webhooks → Add New Webhook: project ka URL, apna Secret (yahi Settings me bhi save karo), event **payment.captured** (Payment Links ke liye **payment_link.paid** bhi). Live mode use karo.

## Accounts

- `index.php` public website, `signup.php` naya account, `login.php` login.
- Har user ko sirf apne projects, payments aur logs dikhte hain.
- Setup wala account **admin** hai. `admin.php` se accounts dekho, block karo, password badlo, sign ups band/chalu karo.
- Naye domain par chalana ho to us domain ko `config.php` ke `ALLOWED_HOSTS` me jodo.

## Hostinger deployment checklist

1. hPanel me subdomain banao, jaise `capi.yourdomain.com`, aur uska SSL on karo.
2. hPanel → PHP Configuration me PHP 8.2 ya naya chuno.
3. Files upload karo (koi ek tarika):
   - **Git:** hPanel → Advanced → Git me repo URL aur branch daalo; folder khali hona chahiye. Private repo ho to hPanel ki SSH key GitHub repo ke Deploy keys me add karo.
   - **ZIP:** GitHub se Download ZIP karo, subdomain ke folder me upload karke extract karo. Hidden file `.htaccess` bhi aani chahiye.
4. `https://capi.yourdomain.com` kholo. Setup screen aayegi.
5. File Manager me `data/setup_key.txt` kholo, key copy karo, phir username aur password (10+ characters) banao.
6. Security check: `https://capi.yourdomain.com/data/app.sqlite` aur `/config.php` dono **403 Forbidden** dene chahiye.
7. Dashboard me Pixel ID aur Conversions API Access Token (Events Manager → Pixel → Settings → Conversions API → Generate access token) save karo.
8. Cashfree Secret Key (Payment Gateway → Developers → API Keys) daalo. Optional hai, par isse nakli webhook reject hote hain.
9. Webhook URL copy karke Cashfree ke Payment Form webhook settings me lagao ([Cashfree docs](https://www.cashfree.com/docs/payments/no-code/payment-forms/webhooks)).

## Meta ke saath test kaise karein

1. Meta Events Manager → apna Pixel → **Test Events** tab kholo, `TEST12345` jaisa code copy karo.
2. Dashboard → Settings → **Meta Test Event Code** me daal kar Save karo.
3. **Test Webhook & CAPI** dabao. `"events_received": 1` aana chahiye.
4. Test Events tab me kuch seconds me `Purchase` (₹499, Server) dikhega.
5. **Zaroori:** test ke baad Test Event Code hata kar Save karo.
6. Aakhir me ek chhoti asli payment (₹1) karke Logs me `Success` check karo.

## Troubleshooting

| Dikkat | Kya karein |
|---|---|
| Log me `Rejected` (signature) | Cashfree Secret Key dobara daalo (test aur live keys alag hoti hain). |
| Log me `Failed` | "View Raw Payload & Response" me Meta ka error padho, theek karke **Retry** dabao (payment ke 7 din ke andar). |
| Test me cURL error / 403 | `config.php` me `APP_URL` me apna poora `https://` address likho. Phir bhi ho to Hostinger support se server ke apne domain par request / firewall check karwao. |
| Cashfree se kuch nahi aa raha | Webhook URL dobara copy karo; token regenerate kiya ho to purana URL band ho jata hai. |
| Password bhool gaye | File Manager se `data/app.sqlite` delete karo. Settings, logs aur webhook URL sab naye banenge. |

## Dhyan dene wali baatein

- Sirf successful payment bheji jaati hai (`PAYMENT_FORM_ORDER_WEBHOOK` + `PAID`, ya `PAYMENT_SUCCESS_WEBHOOK` + `SUCCESS`). Partially paid ignore hoti hai.
- Ek order ID Meta ko ek hi baar jaata hai.
- Customer ka browser data (IP, user agent, fbp/fbc) Cashfree webhook me nahi hota, isliye Meta matching email/phone par hi hogi. Har sale ad se attribute hone ki guarantee nahi hai, aur Meta Diagnostics me in missing fields ki warning aa sakti hai.
- Logs me customer ka poora data (raw payload) save hota hai. Apni privacy policy me Meta ke saath hashed data share karne ka zikr rakho.
- Meta API version `config.php` me hai (`v25.0`). Saal me ek baar update karo.
- Backup: `data/app.sqlite`.

## Local test

```bash
php tests/run.php
```
