# Changelog

## 1.0.3 - 2026-12-22

Freight your airline took on the Bridge itself is in the lists too, as asked in issue #2.

- Freight your airline took on the Bridge itself - claimed or delivered by hand on its page, or delivered by the
  Bridge from a flight report - is listed in "... carries now" and "Delivered by ...", marked "claimed on the
  Bridge" or "delivered on the Bridge", with the flight and the pilot ID the Bridge gives (the pilot only when names
  are on). The module never gives such freight back and never delivers it.
- Every hour the site reads the list of what your airline carries - also when it holds nothing itself - and the
  delivered feed of the Bridge, from where the last reading stopped (the first reading goes 30 days back).
- The flight page says why waiting freight is not taken on a flight: "Waiting at PANC for KLAX, but more than this
  flight takes", with the weight, the room left and whose cargo hold it is counted from.
- The aircraft of the pilot's SimBrief plan counts when the booking names no aircraft (and a cargo hold is written
  down for it). Before, the smallest hold among the aircraft that may fly the flight counted until an aircraft was
  chosen with the booking - a B748 flight was counted with the hold of the smallest aircraft of its airline.
- The share of the cargo hold is 75 % by default (was 50 %); a share saved on the admin page stays as it is. The
  admin page has a slider beside the box, and counts the freight taken on the Bridge itself apart. "Remove all data"
  never gives such freight back.
- A new migration adds three columns to the table ib_lots. To update from 1.0.x: delete the module in Admin -
  Modules WITHOUT "Remove all data", then upload the new zip - phpVMS runs the new migration. The key, the
  settings and the freight stay.

## 1.0.2 - 2026-12-21

The page Interline freight, as asked for in issue #1.

- Each gateway is one line: the shipments waiting there, their weight, and how many of its destinations they are
  for. Open it to see the destinations and the flights; the gateway the pilot stands at is open from the start.
- Only destinations with freight waiting are listed. "All destinations" on the page of a gateway lists every one.
- Every gateway has a page of its own: `/interlinebridge/gateway/PANC`. A code that is no longer one of your
  gateways leads to the list of all gateways.
- Two new lists: what your airline carries now, with the "Fly it by" moment (the piece the Bridge takes back first
  is on top), and what it has delivered (the last 20, with the totals of all time and of the last 30 days).
- New setting, "Show pilot names in the freight lists". Off by default: the two lists name the flight only.
- A network of more than 12 gateways: the waiting lists are read in turn, 12 an hour, the one read longest ago
  first. Before, the gateways after the twelfth were never read.
- The page asks for the cargo holds only of the flights it shows, not of every flight of the network.
- To update from 1.0.0 or 1.0.1: delete the module in Admin - Modules WITHOUT "Remove all data", then upload the
  new zip. The key, the settings and the freight stay.

## 1.0.1 - 2026-12-19

- Your network and your give-back time are read from the Bridge every hour, not once a day: what you change on
  the Connection page of the Bridge reaches your site within the hour, and "Read the network now" is only needed
  to see it at once. One open request an hour (your own page; no key is sent). The list of members is still read
  once a day.
- The hourly run reads the network before it looks at the bookings, so freight is taken by the network of that
  hour.
- "Our network was read" on the admin page and in `php artisan interline` shows the last reading of your own page.
- To update from 1.0.0: delete the module in Admin - Modules WITHOUT "Remove all data", then upload the new zip.
  The key, the settings and the freight stay.

## 1.0.0 - 2026-12-19

First release.

- Partner freight of the Interline Bridge on phpVMS 7 flights: claimed at the booking, delivered when the report is
  accepted, given back when the booking goes without a flight; requests the Bridge did not answer are repeated.
- Pages: Interline freight for the pilots; Interline Bridge in the admin panel with the key, the switches and a
  health check; two blocks for the flight page and the list of bookings of a theme.
- The network and the give-back time come from the Connection page of the Bridge; the code of the airline from the
  key.
- A copy of the site never talks to the Bridge.
- Remove all data gives the freight back first, then removes everything the module keeps.
- Tested on a clean phpVMS 7.0.13: the engine with a stand-in Bridge, and the whole life of the module through the
  site (install, use, switch off and on, update, remove all data, delete).
