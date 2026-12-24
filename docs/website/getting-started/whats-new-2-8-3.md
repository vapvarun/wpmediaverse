# What's New in 2.8.3

MediaVerse 2.8.3 keeps every character members type in titles, comments and reports, keeps counts and category names correct, and finishes tournaments and battles properly when a photo is deleted.

> **Included in Free** unless marked Pro. Paired with MediaVerse Pro 2.8.3 - install and test both together. Pro 2.8.3 requires Free 2.8.3.

## Members

- A "<" typed in the title or description of a photo, album, collection or document is kept. Comments and the details of a report keep everything you type.
- The number of unread messages is correct after every message, and the small texts in a chat message are easier to read.
- **Load More** on Explore works while the member suggestion box is shown.
- In the upload block on a phone, the privacy list stays inside its box.

## Site owners

- A renamed or deleted category or tag shows correctly on its media at once. After the update, a background job corrects category names that were stored before.
- Deleting media also deletes its statistics. The update removes statistics whose media is already gone.
- Explore and message lists ask the database less often.

## Developers

- Titles, names and comments in the REST API are sent as stored: decode HTML entities once. See the [REST API](../developer-guide/rest-api.md).

## Pro

- A player whose photo is deleted stays in the tournament, and a tournament that started without matches is cancelled instead of closing without a champion.
- A tournament match shows both photos during and after the vote, and whom you voted for.
- A photo battle ends when one of its photos is deleted, and shows who won. A battle opened by its link lists your photos.
- Challenge cards and long player names stay inside the card on a phone.
- A story upload that was cut off before the story started is deleted after a day. See [Stories](../pro-features/stories.md).
- The page links of a document work on sites with plain permalinks, and a "<" typed in a folder name or document title is kept.
- Shared documents keep working when the database refused a step of the 2.8.2 update. The update tries that step again.
