# Connecting Your AI Client

If you already use an AI assistant like ChatGPT or Claude, you can connect it to your Extra Chill account. Then you can just ask it to do things on Extra Chill for you, in plain words, without clicking through the site. (Apps like these are also called AI clients.)

For example, you could ask:

- "What shows are coming up in Charleston this weekend?"
- "Mark me as going to the show at the Pour House on Friday."
- "Update my profile bio and add my Bandcamp link."
- "Turn off the email digest but keep my reply notifications."

Your assistant does the work on Extra Chill and tells you what it did. It acts as you, so it can only do what you can already do when you are signed in.

Setting it up takes about two minutes, and you only do it once. You need an Extra Chill account. If you do not have one yet, [create one first](https://community.extrachill.com/login).

## Your connection address

Every AI client connects to the same address:

[https://auth.extrachill.com/wp-json/extrachill-mcp/v1/mcp](https://auth.extrachill.com/wp-json/extrachill-mcp/v1/mcp)

Copy it exactly. It is the only thing your client needs. The sign-in steps happen on their own once you add it.

## Adding Extra Chill to your AI app

**Claude (web or desktop app):**

1. Open Settings, then Connectors.
2. Choose Add custom connector.
3. Name it Extra Chill and paste your connection address.
4. Save it, then choose Connect and finish signing in.

**ChatGPT:**

1. Open Settings, then Apps and Connectors.
2. Under the advanced settings, turn on the option that lets you add your own connectors.
3. Choose Create, name it Extra Chill, and paste your connection address.
4. Leave sign-in set to the option that opens a sign-in page, save it, and finish signing in.

**Other AI apps, including ones that run in a terminal:** look for an option to add a custom connector or tool server, and give it your connection address. Step-by-step setup for those clients is at [extrachill.com/mcp](https://extrachill.com/mcp/).

Menu names change from time to time, and some apps only offer custom connectors on certain plans. If you cannot find these options, check your AI app's own help pages for adding a custom connector.

## Signing in

The first time your client connects, it sends you to Extra Chill to sign in:

1. A sign-in page opens in your browser. Sign in with your usual Extra Chill account.
2. An approval page shows the name of the app asking to connect. Check that it is the app you just set up.
3. Approve, and you are sent back to your AI app. It is now connected as you.

You only do this once. Your app stays connected until you remove it or revoke its access.

## What you can do

Your client can help with the same things you can do when signed in:

- Update your profile, links, email, password, and notification preferences.
- Manage subscriptions to artists, venues, festivals, and scenes.
- Mark shows you are attending and import your concert history.
- Submit event sources, venue claims, and booking inquiries.
- Turn on Artist Platform access for yourself. In Settings → Artist Platform, choose whether you are a musician or work in the music industry, then select Enable Access. Access turns on right away, so you can create artist profiles and link pages.

Artists can also manage the artist profiles and link pages they own. Venue operators can use the guest lists and door check-in available to their venue team. Venue owners can manage their venues. Promoter workspaces are currently available only to Extra Chill team members, and features such as booking, settlement, and reporting are available only to people who have been granted access. Extra Chill team members can reach their team tools.

One connection covers every Extra Chill site.

## What your assistant is allowed to do

Your AI client acts **as your account**, with your access and no more. It can't manage another person's artist profile or a venue you don't have access to.

You approve access to your whole account, not a list of separate permissions. Read each request carefully, especially when your client asks to delete or replace something. The changes are real.

## Revoking access

Go to [your settings](https://community.extrachill.com/settings), then Security → Connected Apps. Revoking access immediately stops the client from renewing its connection. A session already in progress can continue for up to fifteen minutes before its current access expires.

## Connecting from another computer

If your AI client runs on a different computer from your browser, choose its device sign-in option when available. Open the verification page it gives you and enter the displayed code. Only enter a code from an app you started yourself. Continue to the approval page, check the app name, and approve access. When the page says the device is connected, close it and return to your AI app. Keep the client running while you finish.

If the page says the device is connected but the app does not connect, keep the client running and give it time to finish. If approval finishes but your browser shows a connection-refused error, your client may be using a sign-in method that requires the browser and client to run on the same computer. Try device sign-in instead, or ask your client's support team which connection method it supports.
