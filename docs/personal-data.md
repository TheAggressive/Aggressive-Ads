# Personal data

What the plugin stores about people, and what happens to each record when
somebody uses WordPress's personal-data tools (**Tools → Export Personal Data**
and **Tools → Erase Personal Data**). `Workflow\Personal_Data` registers with
both, and adds suggested wording to the site's privacy policy guide.

Core runs the request: it checks who may make one, emails the person to confirm
it, and expires the file. The plugin supplies the rows.

## The rule

- A record that is **only about the person** is exported and erased.
- A record that is **also evidence of business between two parties** is exported
  and kept. The erasure result lists what was kept, and why.
- A record that **may describe somebody else** is not exported.

Erasure does not delete the WordPress account; core leaves that to the
administrator, and so does this.

## Advertisers and staff

| Record | Where | Export | Erasure |
|---|---|---|---|
| Name, email, password | WordPress account | By core | By the administrator, when they delete the account |
| Unfinished email change | User meta `_aggr_email_change` | Yes | Erased |
| Organization membership | Organization post meta | Yes | Kept; removed on the Organizations screen |
| Invitations and access requests | `aggr_org_access` | Yes, including to someone with no account | Erased, unless one is being approved at that moment; found by account once accepted, so a later change of address does not hide it |
| Report emails | `aggr_report_subscriptions` | Yes | Erased; also when the account is deleted |
| Campaign messages the advertiser can see | `aggr_campaign_messages` | Yes | Kept; staff can remove a message's text on its campaign |
| Staff-only campaign notes | `aggr_campaign_messages` | No: they are about somebody else | Kept |
| Quote requests | `aggr_proposals` | Yes | Kept |
| Answers to proposals | `aggr_proposal_versions` | Yes | Kept |
| Activity log | `aggr_audit_log` | Action, result, time and address code; not the message or context | Kept, until the retention in Settings if one is set |
| Which organization staff are acting for | User meta `_aggr_acting_as` | No: a session that expires by itself | Expires |
| Who reviewed, approved, assigned or created something | Account ids on campaigns and creatives, and in `aggr_creative_decisions`, `aggr_proposals`, `aggr_proposal_versions`, `aggr_codes`, `aggr_renewals`, `aggr_delivery_shortfalls`, `aggr_sales_dismissals`, `aggr_conversion_credentials`, `aggr_orders`, `aggr_commercial_accounts` and `aggr_commercial_eligibility` | Through the activity log | Kept |

## Visitors

| Record | Where | Kept for |
|---|---|---|
| Ad shown, seen or clicked, with a code made from the IP address | `aggr_events` | The tracking retention in Settings |
| How many times an ad was shown, for frequency caps | Expiring cache entry, under the same code | The length of the cap |
| Conversions reported by an advertiser | `aggr_conversions` | The tracking retention in Settings |
| Rate-limit counters | Expiring cache entry, under a hash of the address | Minutes to hours |

The code is an HMAC of the address with a salt that changes every day
(`Fill_Token::ip_hash()`), so it cannot join one day to the next. No raw address
is stored and no cookie is set. None of this can be looked up from an email
address, so a personal-data request cannot find it, and the suggested policy
text says what is collected instead.

A conversion carries the order reference the advertiser chose to send. The
publisher cannot tell who it belongs to.

## Sent elsewhere

| Recipient | What | When |
|---|---|---|
| Stripe | The organization's name and its owner's email address | The organization is first invoiced online |

Erasing somebody here does not erase them at Stripe. Do that in the Stripe
dashboard.

## Adding a store

A new table or meta key that identifies a person gets a row above, and, if the
rule calls for it, a group in `Personal_Data` and a line in
`PersonalDataTest::fill()`. `PersonalDataTest` fails while a table with a column
naming a person, or a key stored against an account, is missing from this page.

Consent signals and gating identifiers on them are P27 (#271), not this.
