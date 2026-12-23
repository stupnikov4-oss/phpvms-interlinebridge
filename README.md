# Interline Bridge for phpVMS

Partner freight of the [Interline Bridge](https://bridge.pac-va.com) on the flights of your phpVMS 7 airline.

The module claims partner freight automatically for eligible booked flights out of your gateways. The selected
payload policy controls whether the claim happens at booking or during SimBrief generation. An accepted flight
report records delivery on the Bridge, and an unused reservation can return to the waiting list.

The Interline Bridge is the freight exchange of Interline Freight Partners, an alliance of virtual airlines. An
airline needs to be a member and to have an API key of the Bridge. This module is written by AirCrewCentral, a
member airline, and is free and open source (MIT).

## What it does

**For your pilots**

- A page **Interline freight** (in the menu of the site while the connection is on). Each gateway is one line: the
  shipments waiting there, their weight, how many of its destinations they are for. Open it to see the
  destinations and the flights of yours that take the freight there; the gateway the pilot stands at is open from
  the start. Only destinations with freight waiting are listed; all of them are one click away.
- Every gateway has a page of its own, for example `/interlinebridge/gateway/PANC` - a link to put in a briefing or
  in your Discord.
- On the same page: what the pilot carries now and by when it has to be flown, his last deliveries, and for the
  whole airline - what it carries now and what it has delivered. Pilots are named in those two lists only if you
  choose so (Settings).
- Freight your airline took **on the Bridge itself** - claimed or delivered by hand on its page (its crew page), or
  delivered by the Bridge from a flight report - is in those two lists too, marked "claimed on the Bridge" or
  "delivered on the Bridge", with the flight and the pilot ID the Bridge gives. The module never gives such freight
  back and never delivers it: that stays with the Bridge and whoever took it there.
- On the page of a flight: the freight on board, or that partner freight may be waiting for this flight. Freight
  that waits for this flight's destination but is more than the flight takes is named, with the weight and the
  room left, and why: the share of the cargo hold and whose hold it is counted from.
- In the list of bookings: one line per flight that carries partner freight.
- Allocation and delivery are automatic. Legacy allocation starts at booking. Included and additive allocation
  uses the selected aircraft and generated load when the pilot creates a SimBrief OFP.
- Landed at an alternate: the piece stays on board and is delivered by the next accepted flight to its destination -
  also when phpVMS handles the diversion itself and takes the flight off the report.
- "Fly it by": the Bridge gives a piece back to its waiting list if it is not delivered within the give-back time
  your airline set on the Bridge. The pages tell the pilot the moment.

**For the administrator**

- A page in the admin panel, **Interline Bridge**: the API key, the switches, the airlines and flights that carry
  partner freight, the share of the cargo hold, your network as the Bridge holds it, and a health check that says
  what is wrong and what to do about it.
- Buttons to check the key, read the network and make one run now; the command `php artisan interline` does the
  same on the server.
- If the Bridge does not answer, the module asks again later by itself (a minute, then longer, up to an hour apart).

## Requirements

- phpVMS 7 (tested with 7.0.13), PHP 8.1 or newer, MySQL or MariaDB.
- **The cron of phpVMS must run** (Admin > Maintenance shows the line to add). Bookings and accepted reports are
  handled the moment they happen; the hourly cron repeats what the Bridge did not answer, notices bookings that
  phpVMS removed by itself and reads what waits at your gateways.
- Membership of Interline Freight Partners and an API key of the Bridge.
- At least one **gateway** with the airports beyond it, set on the
  [Connection page of the Bridge](https://bridge.pac-va.com/app/connection), and cargo flights in phpVMS from the
  gateway to those airports.

## Install

1. Download `InterlineBridge-x.y.z.zip` from the [releases](https://github.com/stupnikov4-oss/phpvms-interlinebridge/releases).
2. Admin > Modules > **Add New**, choose the zip, upload. phpVMS unpacks it, enables the module and creates its
   tables.
3. Admin > **Interline Bridge** appears in the menu of the admin panel.

(Or unpack the zip into the `modules` folder of phpVMS, so that there is `modules/InterlineBridge/module.json`, and
enable the module in Admin > Modules.)

## Connect to the Bridge

1. On the [Connection page of the Bridge](https://bridge.pac-va.com/app/connection), create an API key.
2. In Admin > Interline Bridge, paste it into **API key**, leave "Switch the connection on, check the key and read
   our network now" ticked, and press **Store the key**.
3. The page answers with the code of your airline on the Bridge and the size of your network, for example
   "The Bridge confirms: the key belongs to ABC (Your Airline). Our network on the Bridge: 2 gateways, 5 airports."

The key is stored on your server in `storage/app/interlinebridge/` and is never shown again, not even to an
administrator. Freight is not taken yet: that is the next switch.

## Settings

| Setting | What it does |
|---|---|
| Connection to the Interline Bridge | Off: the site sends nothing to the Bridge and reads nothing from it. |
| Take partner freight automatically | Allows new claims. Previously claimed freight can still be delivered or returned when new claims are off. |
| Interline payload policy | **Legacy booking allocation** preserves the default for installed sites. **Included in generated cargo** uses part of the generated freight weight. **Added to generated cargo** increases the freight sent to SimBrief within capacity. |
| Flights that carry partner freight | **Cargo flights only** (phpVMS flight types F, A, H, M, Q, R, L) or **every flight whose aircraft has a cargo hold**. |
| Airlines that carry partner freight | Tick the airlines of your site that take part. None ticked: all of them. |
| Share of the cargo hold | Partner freight may take up to this share of the cargo capacity of the aircraft (10 to 100 %, default 75 %; a box and a slider). A share you saved on this page stays as it is when you update. |
| Show pilot names in the freight lists | Off (default): the lists of what your airline carries and has delivered name the flight only. On: they also name the pilot - the pilot ID and the name as phpVMS shows it to other pilots (the first name and the first letter of the last name). Only pilots signed in to your site can open that page. |

Under **Legacy booking allocation**, cargo capacity is the cargo capacity of the subfleet, or else its largest cargo fare (a number or a percent, as
phpVMS reads it), in the weight unit of your site. With an aircraft chosen at the booking, that aircraft counts; else
the aircraft of the pilot's SimBrief plan for the flight, when a hold is written down for it; otherwise the smallest
hold among the subfleets of the flight (for a flight without subfleets, among the subfleets of its airline). A pilot who
plans the flight with SimBrief after the booking gets his aircraft's hold at once. When he opens the flight in ACARS, the
aircraft he opens it with counts, whatever the booking or the plan said: until the aircraft leaves the gate the site
takes what still fits.

### Included and additive payload

Run the normal phpVMS module update to install the payload-plan migration. Then choose a payload policy under
**Admin → Interline Bridge**. Both new policies apply to eligible booked flights planned in phpVMS 7.0.13
using the stock **seven** or **beta** SimBrief form. Pilots use the usual Generate button.

- **Included** uses whole partner shipments within the generated freight and submits the native load values.
- **Additive** sends the sum of native freight and confirmed partner freight to SimBrief. It uses the same
  0.1-thousand-unit freight increments as the native form and counts rounding up against the capacity limit.
- Both policies use the site's kg or lb setting and apply the configured share to the cargo hold. The module
  uses the selected subfleet's capacity or the largest effective cargo fare and applies a smaller airframe
  cargo limit when available. Passenger baggage, native freight, and available payload limits reduce the space
  available for additive freight. Additive planning requires a known payload limit or a known operating empty
  weight and MZFW. phpVMS's imported SimBrief airframe data supplies those limits when available.
- Use the dispatch unit that matches the site setting. For an unknown airframe, missing or invalid load data,
  insufficient space, or an unconfirmed claim, the pilot gets the normal SimBrief flow. The module's
  administration page and phpVMS log show the reason. Refresh the SimBrief airframe catalog if the selected
  profile is absent. Custom themes need the native form and layout hooks used by the stock themes.

The module checks the returned OFP and retains only whole shipments supported by its actual freight and aircraft.
An OFP discarded through native regeneration can keep its reservations for up to 15 minutes while a fresh load is
prepared. A fresh preparation starts from phpVMS's generated load. An abandoned preparation, cancelled booking,
rejected report, or incompatible aircraft can return freight to the Bridge. Already dispatched flight plans are
read as filed. An ACARS that associates an OFP can use phpVMS's normal association. If it reports only the booked
flight and aircraft, the module requires a single matching verified OFP before crediting freight. Legacy
reservations may still complete under the original rules when they have not been taken into a new payload plan.

The module uses phpVMS's native fare, compensation, finance and ACARS export flows. It uses the existing Bridge API
routes, headers and request bodies.

Your **network** (gateways and the airports beyond them) and your **give-back time** are set on the Connection page
of the Bridge, not in the module. The module reads them every hour; "Read the network now" reads them at once.

A good way to start: switch the connection on, leave "take partner freight" off for a day, look at the page
Interline freight and at the health check, then switch it on.

## Show the freight in your theme

The page **Interline freight** works with any theme. The page of a flight and the list of bookings belong to your
theme, so the module brings two small blocks and you decide where they go: one line each in two files of the
theme.

For the default theme of phpVMS 7 (**seven**), in `resources/views/layouts/seven/flights/`:

- `show.blade.php` (the page of a flight): put this line directly above `@include('flights.map')`
  ```
  @includeIf('interlinebridge::blocks.flight', ['flight' => $flight])
  ```
- `table.blade.php` (the list of flights and My Bids): put this line directly below `<div class="card-footer">`
  ```
  @includeIf('interlinebridge::blocks.bid', ['flight' => $flight])
  ```

For another theme: the same two lines, wherever the page has the flight in `$flight`.

Use `@includeIf`, not `@include`: with `@includeIf` the pages of the theme still open when the module is switched off
or deleted. A block shows nothing to a guest or to a pilot it has nothing to say to, and if something goes wrong
inside a block, the page opens without it.

An update of phpVMS can replace the files of the seven theme. To keep your lines, make a small theme of your own that
extends seven: a folder `resources/views/layouts/mytheme/` with a `theme.json` of
`{"name": "mytheme", "extends": "seven"}` and copies of only these two files, then choose it in Admin > Settings >
General > Theme.

## A site with freight rules of its own

Most sites need nothing from this section. It is for a site that already carries freight by rules of its own -
contracts, charters, a cargo module - and wants some bookings to stay with those rules.

Before the module takes partner freight for a booking, it asks: it sends the event `interlinebridge.booking` with
one object - `user_id`, `flight_id`, `dpt`, `arr` (the two airports of the flight, in capitals), `shipment` and
`kg`. A listener that answers `false` keeps what it is asked about. Any other answer, or no listener at all, leaves
it to the module.

- `shipment` is `null`: the question is about the booking as a whole. `false` - the module takes no partner freight
  for this booking and says nothing about it on the page of the flight.
- `shipment` is the ID of a shipment on the Bridge and `kg` its weight: the module is about to take this very piece
  for the booking - or to take it up again, when the Bridge shows that your airline carries a piece the module had
  written off. `false` - the module leaves the piece alone. If your airline does carry it, it is listed as "claimed
  on the Bridge", like any freight the module did not take itself - unless your site says better (below).

```php
// in the boot() of a service provider of your own module
Event::listen('interlinebridge.booking', function ($booking) {
    // your own rule; for example: this flight is a leg of a contract of this pilot
    return MyContracts::hasLeg($booking->user_id, $booking->flight_id) ? false : null;
});
```

- Every listener is asked, and one `false` is enough.
- The question about a booking is also asked for the page of a flight before it is booked, so the answer must not
  depend on the booking being there.
- A listener that throws: what it was asked about is left alone in that run, and the site log says so (once in ten
  minutes). Two programs claiming the same freight would be worse than a claim made an hour later.
- Freight the module already holds for a booking stays with it: it is delivered or given back as always.
- The run counts the bookings left: "bookings left to the site's own freight rules" after "Run now", `left` in the
  report of `php artisan interline sync`.

The page of the pilots lists everything your airline carries, also what your own rules took. To have it named, listen to
`interlinebridge.taken`: the listener is given the IDs of the listed shipments the module did not take itself, and answers
with a few words (up to 40 characters) for those it knows. They are shown instead of "claimed on the Bridge" and "delivered
on the Bridge".

```php
Event::listen('interlinebridge.taken', function (array $shipments) {
    return MyContracts::carrying($shipments);   // for example ['PAC-1234' => 'on a contract']
});
```

## Discord

The module does not post to Discord, and nothing has to be set up for it. The Bridge itself posts new freight at your
gateways to a Discord channel of your airline: on its Connection page, "Discord webhook for freight alerts" (a webhook
of the channel, made in Discord under the channel's Integrations > Webhooks), then "Send a test alert".

"Keep your Discord flight feed" on the same page is for airlines that send their flight feed to the Bridge instead of
using the API. With this module you do not need it: the Discord notifications of phpVMS (Admin > Settings >
Notifications) stay pointed at your own Discord.

## What the module sends to the Bridge

- To read: who the key belongs to, the freight waiting at your gateways, the freight your airline holds, what your
  airline delivered (the delivered feed), one piece by its id; and the open pages of the Bridge with the list of
  members and your own page (your network, your give-back time, the moments your pieces go back).
- To claim and to deliver a piece: the pilot ID as phpVMS shows it (for example `ABC0042`) and the flight (airline
  code and flight number, for example `ABC1234`). A give-back sends nothing but the id of the piece.
- Never a name, an e-mail address or anything else of a pilot. The API key goes only to the Bridge, over HTTPS,
  in the header of the request; the open pages are read without it.

How often: one short run after a booking, a removed booking, a SimBrief plan, a flight opened in ACARS or an accepted
report; one run an hour (the cron of phpVMS), and one when you store the key or turn a switch on; every five minutes
only if a request is waiting to be repeated. The payload policies also make a bounded Bridge request during SimBrief
preparation, before the browser submits the load. Your own page on the Bridge - your network and your give-back time - is
read once an hour; the list of members once a day. The hourly run reads the waiting lists of up to 12 gateways; a
larger network is read in turn, the list read longest ago first. It also reads the list of what your airline carries
and the delivered feed (from where the last reading stopped; the first one goes 30 days back), so that freight taken on
the Bridge itself reaches the lists.

### Payload validation

With the module at `modules/InterlineBridge` in a phpVMS 7.0.13 source checkout, run the automated integration
tests from the phpVMS root. They use the stock SimBrief routes and views, a test database, and simulated SimBrief
and Bridge responses.

```sh
vendor/bin/phpunit modules/InterlineBridge/Tests
```

For site acceptance, generate an OFP in each policy using a passenger aircraft and a dedicated freighter, then
import the additive OFP through Stratos or your usual ACARS. Verify the freight in the OFP and the Bridge
reservation against the selected aircraft and dispatch units. Regenerate on a different tail, cancel an unflown
booking, and reject a test report to verify the reservations on that site's Bridge connection.

## A copy of your site

The key is tied to the address of the site it was stored on (APP_URL). A copy of the site - the same files and
database under another address, such as a test site - reads the connection as off and never talks to the Bridge:
it cannot claim freight your real site is responsible for. If the real site moves to a new address, paste the key
again there.

## Commands

```
php artisan interline              status: the switches, the key (stored or not), the network, the freight
php artisan interline probe        a read-only look at the answers of the Bridge; it changes nothing
php artisan interline sync         one run now (what the hourly cron does)
php artisan interline networks     read the network and the give-back time from the Bridge now
php artisan interline key          store the API key (it is asked for and typed unseen)
php artisan interline forget-key   remove the stored key
php artisan interline on claim     switch on (or off): enabled, claim
php artisan interline log          the last requests to the Bridge and the last lines of the module in the site log
```

The key is never printed. The output of `probe` holds no ids, descriptions or pilot IDs and can be sent to whoever
helps you.

## Update

In Admin > Modules, delete the module and add the new zip. This preserves your settings, key, freight and theme
integrations. phpVMS runs pending module migrations when the new zip is added. The **Remove all data** action is
for uninstalling the module and releasing its reservations.

## Uninstall

1. Admin > Interline Bridge > **remove all data of the module**, type the confirmation. The freight your pilots hold
   is given back to the Bridge first, followed by removal of the tables, files, request log and migration records.
   The module then switches itself off.
2. Admin > Modules: delete the module.
3. If you put the two lines into your theme, they can stay (they show nothing) or go.

Step 1 removes the module's database tables before phpVMS deletes its files.

## When something is wrong

The health check at the top of Admin > Interline Bridge names the problem and the fix, for example:

| It says | Do this |
|---|---|
| The connection is on, but no API key is stored | Paste the key. |
| The Bridge does not accept the key | Make a new key on the Connection page of the Bridge and paste it. |
| No airport is named for a gateway | Name the airports on the Connection page of the Bridge (an empty list means "anywhere" there, and nothing here). |
| No flight can be booked for a route | Add a cargo flight for it in phpVMS, or take the airport off the Connection page. |
| No aircraft with a cargo hold flies a route | Give the subfleets a cargo fare or a cargo capacity. |
| The hourly run has not happened for some hours | Set up the cron of phpVMS. |
| Requests have failed three times or more | The module keeps asking; `php artisan interline log` shows the answers. |

## The data of the module

- The table `ib_lots`: one row for each piece of partner freight the site took.
- The table `ib_payload_plans`: the current Interline preparation and reconciled OFP for each planned booking.
- The folder `storage/app/interlinebridge/`: the settings, the key, whose key it is, your network as last read,
  what waits at your gateways, when the cron last came by.
- The request log `storage/logs/interlinebridge.log`: time, request, answer and how long it took; no key, no pilot.

## Support

Questions and problems with the module: the [issues of this repository](https://github.com/stupnikov4-oss/phpvms-interlinebridge/issues).
Questions about the Bridge itself, membership and keys: the Interline Bridge.

## Licence

MIT, see [LICENSE](LICENSE).
