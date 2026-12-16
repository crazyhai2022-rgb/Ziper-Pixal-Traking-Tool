# Deploy prompt

Neeche wala prompt Claude (Hostinger connector ya browser access ke saath) me paste karo. `<SUBDOMAIN>` badal dena.

```text
Mera PHP app Hostinger shared hosting par deploy karo.

Repo: https://github.com/crazyhai2022-rgb/Ziper-Pixal-Traking-Tool (branch: feature/capi-middleware)
Target: <SUBDOMAIN> (jaise capi.mydomain.com)

Steps:
1. Repo ka README.md padho.
2. Subdomain check karo (na ho to banane se pehle mujhse pucho). PHP 8.2+ aur SSL on hona chahiye.
3. Sirf ye files subdomain ke root folder me upload karo: .htaccess, index.php, login.php, signup.php, admin.php, logo.svg, dashboard.php, webhook.php, logout.php, config.php, db.php, auth.php, capi.php, stats.php, report.php, ui.php, view_home.php, view_settings.php, view_logs.php. data/, tests/, .git upload mat karna.
4. Us folder me pehle se koi file ho to delete ya overwrite karne se pehle mujhe list dikhao.
5. Verify karo:
   - https://<SUBDOMAIN>/ par setup/login page khulta hai
   - /config.php, /db.php, /capi.php, /data/app.sqlite sab 403 dete hain
   - https://<SUBDOMAIN>/webhook.php browser me kholne par 405 "Only POST is allowed" aata hai
6. Password, access token ya secret key mujhse chat me mat maango. Admin account aur dashboard settings main khud bharunga.
7. Aakhir me batao kya hua, kya verify hua aur kya baaki hai.
```
