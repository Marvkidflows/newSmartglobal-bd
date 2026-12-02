# Management image review

Every image reachable in the supplied materials was opened and read directly from the file (not from a description). Text is transcribed **as printed**; where something is unclear it says so. Nothing here is an approved requirement: it is what the images say, and what a form *could* be built from. The Registration Team and Management decide the actual questions, documents and rules.

**Not images / not accessible:** the upload named `assets` is an **empty 0-byte file** (no image content); `index.html` is a text file; `backend/public/favicon.ico` is a **0-byte** file (not an image). No other image, PDF or design file exists in either ZIP or in the conversation attachments.

## A. The five programme flyers (supplied by Management)
Originals are preserved byte-for-byte in `database/assets/registration-flyers/` (all 1170 × 1280 px JPEG) with `flyers.json`, and are imported into the form flyer library by `php artisan registration:import-flyers`, from where the Registration Team attaches, replaces or changes them per form in the workspace (no developer, no source change).

**Elements common to all five:**
- Logo: stylised blue **"SSI"** with a small ascending bar-chart icon and swoosh, beside the words **"SMART SYSTEM INVESTMENT"** and the tagline *"Invest with Purpose."*
- Top-right banner: **"2027 PROGRAMME"** / **"SPECIAL BENEFITS INITIATIVE"** (capitalised on flyer 1, title-case on the others).
- Footer, with icons: website **www.smartsysteminvestmentglobal.com** · TikTok **smartsysteminvestment** · Instagram **investsnartx** (as printed; it may be a typo for "investsmartx" — **unconfirmed**).
- Registration window box (calendar icon): **"REGISTRATION WINDOW 1 – 15 DECEMBER 2026"**.
- Branding to preserve: deep navy blue and metallic gold with white and sky-blue; bold sans-serif headings with italic serif taglines; gold ribbon labels; photographic people imagery.
- **Missing on all five:** any phone number, email address, physical address, application URL, eligibility rule, age limit, required document, fee statement, closing time of day, or time zone.

### 1. `photo_2026-11-22_22-51-42.jpg` — SSI Kids Future Project
- Title: **"INTRODUCING SSI KIDS FUTURE PROJECT"**; tagline *"Invest in Their Tomorrow, Today."*; closing line *"A Brighter Future for Our Children."* Bottom strap: "SMART SYSTEM INVESTMENT (SSI)". **No step number** (flyers 2–5 are numbered Step 2–5).
- Purpose text: "The SSI Kids Future Project is designed to support the educational growth and bright future of our young ones through engaging tasks and rewarding benefits."
- HOW IT WORKS: "Complete assigned tasks through your dashboard." · "Earn eligibility for exciting kids' benefits." · "Give your children the support they deserve."
- KEY BENEFITS: Educational Support and Learning Resources · School Materials Assistance · Academic Rewards · Back-to-School Support · And More…
- Audience: children (young learners); the "How it works" wording addresses parents/guardians ("your children").
- Image: smiling schoolgirl at a desk with books, globe and pencils.
- Form relevance: programme name, registration window (opens/closes), banner/flyer. **Whether and what child or guardian information is collected is undecided — no child data fields have been created** (Management must confirm data requirements and consent wording first).
- Unclear: what "assigned tasks through your dashboard" means for an applicant who has no dashboard; whether "eligibility" is checked.
- Use as flyer/banner: **Yes**.
- SHA-256 prefix `3f4a2ae07b677086`.

### 2. `photo_2026-11-22_22-52-04.jpg` — SSI Family Benefits Project (Step 2)
- Title: **"STEP 2 SSI FAMILY BENEFITS PROJECT"**; tagline *"Together, We Thrive!"*; *"A Stronger Family, A Brighter Future."*; call to action *"Join the SSI Family Benefits Project Today!"*
- Purpose text: "The SSI Family Benefits Project is designed to support the wellbeing of our investors and their families with practical and rewarding benefits."
- KEY BENEFITS: Grocery Support · Family Welfare Packages · Household Essentials · Family Health-Service Vouchers · Special Seasonal Assistance. (No "How it works" panel.)
- Audience: **"our investors and their families"** — i.e. possibly existing investors only.
- Image: smiling family of four outside a modern building.
- Form relevance: probably a form visible on the **investor dashboard**; the flyer's audience statement is the only evidence. **Undecided by Management.**
- Use as flyer/banner: **Yes**. Hash prefix `5ebbc15ea2aa8724`.

### 3. `photo_2026-11-22_22-51-46_1.jpg` — SSI Business Benefits Project (Step 3)
- Title: **"STEP 3 SSI BUSINESS BENEFITS PROJECT"**; tagline *"Grow Your Business, Build Your Future!"*; *"Empowering Businesses, Creating Opportunities."*
- Purpose text: "The SSI Business Benefits Project is designed to support entrepreneurs, small and medium businesses, and aspiring business owners."
- HOW IT WORKS: "Complete assigned tasks through your dashboard." · "Participate in business-related activities." · "Earn rewards and unlock business benefits."
- KEY BENEFITS: Business Growth Support · Marketing & Advertising Credits · Business Development Training · Branding Support · Business Equipment Assistance.
- Audience: entrepreneurs, small and medium businesses, aspiring business owners.
- Image: man in a navy suit; woman in an apron beside an "OPEN" sign in a shop.
- Form relevance: programme name, window, flyer. Business-specific questions (business name, sector …) are **for the Registration Team to define**; none were assumed.
- Use as flyer/banner: **Yes**. Hash prefix `9bfb592e1276c5bd`.

### 4. `photo_2026-11-22_22-51-57.jpg` — SSI Education & Scholarship Project (Step 4)
- Title (as printed): **"STEP 4 SSI EDUCATION& SCHOLARSHIP PROJECT"** (the "&" runs into the word); tagline *"Learn. Grow. Achieve!"*; *"Invest in Knowledge, Secure a Brighter Future."*
- Purpose text: "The SSI Education and Scholarship Project is designed to support students and learners with access to quality education and professional development."
- KEY BENEFITS: Tuition Assistance · Online Learning Resources · Professional Courses & Training · Scholarship Opportunities · Certification Sponsorship.
- HOW IT WORKS: 1 "Complete assigned educational tasks through your dashboard." 2 "Participate in learning activities, quizzes and research." 3 "Earn rewards and unlock scholarship benefits."
- Audience: students and learners.
- Image: smiling graduate in a navy cap and gown holding a diploma, with two other graduates behind.
- Form relevance: programme name, window, flyer; student/academic questions and documents are **for the Registration Team to define**.
- Use as flyer/banner: **Yes**. Hash prefix `89b8fafe6c1bb5bc`.

### 5. `photo_2026-11-22_22-52-01.jpg` — SSI Healthcare Support Project (Step 5)
- Title: **"STEP 5 SSI HEALTHCARE SUPPORT PROJECT"**; tagline *"Healthy People, A Healthier Tomorrow!"*; *"Invest in Your Health, Invest in Your Future."*
- Purpose text: "The SSI Healthcare Support Project is designed to support your health and well-being through practical tasks and valuable healthcare benefits." (The last words are **garbled in the image** — printed approximately "valuble healtntare benefits"; transcribed here as intended; **unconfirmed**.)
- KEY BENEFITS: Medical Assistance Grants · Health Screening Vouchers · Health Insurance Support · Family Medical Support · Wellness & Preventive Care.
- HOW IT WORKS: 1 "Complete assigned health-related tasks through your dashboard." 2 "Participate in wellness activities, surveys and research." 3 "Earn rewards and unlock healthcare benefits."
- Image: a doctor, a woman and a child giving thumbs-up in front of a building with a sign reading "HEALTHCARE FOR ALL".
- Form relevance: programme name, window, flyer. **Health information is sensitive; none is collected unless Management approves.**
- Use as flyer/banner: **Yes**. Hash prefix `a1d619927508293c`.

## B. Brand images inside the frontend repository
| File | Size | What it shows | Notes |
|---|---|---|---|
| `public/logo-full.png` | 584 × 595 | Navy square with white frame; white ascending arrow over four bars bearing the symbols △ □ ○ ✕; text **"SMART SYSTEM FINTECH SOLUTIONS"** | **Brand-name mismatch**: the flyers say "Smart System Investment (SSI)"; this logo says "Smart System **Fintech Solutions**". Management should confirm which is current. |
| `public/logo-mark.png` | 498 × 479 | The same square mark without text | — |
| `public/apple-touch-icon.png` | 180 × 180 | The same mark | site icon |
| `public/favicon-192.png`, `favicon-32.png` | 192², 32² | The same mark | site icon (32 px version is legible only as a bar-chart arrow) |
| `backend/public/favicon.ico` | **0 bytes** | not an image | empty file shipped with the backend |
These are brand assets, not flyers: **not** imported into the flyer library. The flyers use a different "SSI" logo that exists only inside the flyer images.

## C. What this review means for the forms (no decision taken)
- The flyers show **five** programmes (Kids Future, Family Benefits, Business Benefits, Education & Scholarship, Healthcare Support). Management's latest note names three; all five flyers are in the library and **no form was created for any of them**.
- All five share the window **1 – 15 December 2026** → set as the form's opening/closing dates by the Registration Team. The flyers give **no times or time zone**; the system treats `closes_at` as exclusive (the form closes at that instant), so "15 December" needs an explicit end time (for example 16 December 00:00) — a Management decision.
- The flyers imply a post-approval **dashboard/tasks** experience ("complete assigned tasks through your dashboard"); this system deliberately builds none and creates no accounts — workflow remains undecided.
- Each programme's questions and documents, eligibility, consent and data-protection wording, child/guardian data (Kids), health data (Healthcare) and the applicant selection criteria are **not stated on any image** and were **not invented**.
