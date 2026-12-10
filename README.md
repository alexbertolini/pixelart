# Pixel Art

A small browser pixel-art editor with a "replicate the code" game mode, written as a single PHP page. Inspired by [pixiliart.com](https://pixiliart.com).

Drawing is rendered locally with JavaScript on `<canvas>` for instant response, and the state is saved to the PHP session in the background. A password-protected **boss** can store a picture's pixel code in MySQL and get a six-digit id. Anyone can then enter that id to load the code, and has to recreate the picture on a blank canvas using only the code as a guide, while a progress gauge tracks how close they are.

## Features

**Drawing (everyone)**
- Resolution from 4×4 up to 100×100 pixels, with the artwork kept where it still fits when you resize
- Palette of the 25 most common colours plus a "no colour" eraser
- Hovering over a palette swatch, or over a colour square in the pixel code panel, shows the colour's name right away
- Pen tool: click or drag to paint; fast drags are filled in so there are no gaps (touch screens work too)
- Light-gray / dark-gray checkerboard for empty pixels
- Clear canvas button
- **New** button (top left, next to the title): after a confirmation window (a picture of a bin, the saved code highlighted if there is one, or a warning and a **Save my work first** button if not), starts again with an empty canvas. It also forgets any loaded picture and the current saved-work code; work already saved with a code stays in the database and can be opened again with that code.
- Autosave to the PHP session about 0.4 s after you stop drawing, restored on reload
- **Save my work** stores the canvas in the database and shows a random **8-digit code**. The code stays the same every time you save the same picture (each save overwrites the previous one), so you can enter it in the **Code** panel later, from any browser, to carry on where you left off. Loading a different picture, or uploading one, starts a new work with its own code.

**Game mode (everyone)**
- Enter a six-digit picture code in the **Code** panel to load a stored picture's pixel code (an eight-digit code restores saved work instead)
- The canvas is resized to the picture's resolution and left **blank**; the code appears in the pixel coding panel as "Code to replicate"
- A **Progress** gauge shows 0% on the blank canvas and reaches 100% only when every pixel matches the code
- The game survives a page reload

**Boss panel (password protected)**
- Unlock with the boss code to reveal the option toggles and the Save picture button; **Lock** hides them again (the toggle values stay in effect)
- Toggles:
  - **Grid marks** (default ON)
  - **Row/column numbers**, starting at 1:1 in the top-left corner (default **ON**)
  - **Highlight row/column** under the pointer, drawn as edge outlines so the current pixel keeps its colour; the matching code line is highlighted too (default **ON**)
  - **Pixel coding** (default OFF): a live code panel for whatever is on the canvas
  - **Preview of the picture** (default OFF): while a picture code is loaded, shows that picture at half the size of the canvas cells, next to the empty grid
- **Upload image** converts a picture into the editor (see [Uploading images](#uploading-images)); check it, tidy it with the pen, then **Save picture**
- **Save picture** stores the current image's pixel code in MySQL and returns a random six-digit id
- **Sketchbook** lists everything players have saved with **Save my work**: a preview of their canvas, the 8-digit code, which picture they are working on and how complete it is, and when it was last saved. 🗑 deletes one saved work and **Delete all** empties the sketchbook (both ask for confirmation). Like the gallery it shows the newest 200.
- **Gallery** opens a window with every picture in the database: a small preview, its six-digit code, its size and date, and an expandable view of its pixel code. The 🗑 icon deletes a picture from the database (after a confirmation; this cannot be undone). The gallery shows the newest 200 pictures and says how many there are in total.

Switching **Pixel coding** on replaces the game's code with the live code of the canvas.

## Requirements

- PHP 7.4 or newer with the `pdo_mysql` extension and sessions enabled
- MySQL 5.7+ or MariaDB, with a database already created
- A modern browser (canvas, Pointer Events and `fetch`)

## Installation

1. Copy `index.php` and `ww_config.php` to a folder served by PHP.
2. Create an empty MySQL database (for example `pixelart`).
3. Edit `ww_config.php` (see [Configuration](#configuration)). **Change the boss code.**
4. Open the page. For a quick local test:

   ```bash
   php -S localhost:8000 index.php
   ```

   then visit <http://localhost:8000>.

The table is created automatically the first time something is saved.

## Configuration

All settings live in `ww_config.php`, which returns an array:

| Key | Default | Meaning |
|---|---|---|
| `db_host` | `127.0.0.1` | MySQL host |
| `db_port` | `3306` | MySQL port |
| `db_name` | `pixelart` | Database name (must already exist) |
| `db_user` | `root` | Database user |
| `db_pass` | *(empty)* | Database password |
| `db_charset` | `utf8mb4` | Connection charset |
| `db_table` | `pixel_art` | Table for stored pictures (letters, digits and `_` only) |
| `db_sessions_table` | `pixel_sessions` | Table for players' saved work (same rules) |
| `boss_code` | *(empty: boss panel disabled)* | Password for the boss panel; `ww_config.php` ships with a value, change it |

If the file or a key is missing, `index.php` falls back to these defaults. Requesting `ww_config.php` directly returns a 403.

## Sample pictures

`sample_images.sql` creates the table (if needed) and inserts 20 ready-made 20×20 pictures, using `INSERT IGNORE` so it can be re-run safely. If you changed `db_table`, edit the table name in the file first.

```bash
mysql -u root -p pixelart < sample_images.sql
```

| Code | Picture | Code | Picture |
|---|---|---|---|
| 252721 | Heart | 398286 | Coffee |
| 125587 | Smiley | 604990 | Sword |
| 345649 | Pine tree | 841109 | Rainbow |
| 312126 | House | 224106 | Space invader |
| 325448 | Star | 634093 | Ice cream |
| 460123 | Apple | 163740 | Fish |
| 415346 | Sun | 111342 | Rocket |
| 327015 | Mushroom | 881392 | Ghost |
| 461443 | Flower | 470784 | Cherries |
| 587625 | Cat | 407552 | Crescent moon |

## Uploading images

The boss can turn an existing picture into a stored pixel code: **Upload image…**, check the result on the canvas, fix anything with the pen, then **Save picture**. The conversion runs entirely in the browser; the image is never sent to the server, and only the resulting pixel code is saved.

Two kinds of image work:

- **Drawn grids** such as printable colour-by-number sheets: thin dark grid lines, optionally with a frame, row/column labels, a title or a colour legend around them. The grid is found automatically, so the cell count is detected for you (up to 100×100) and anything outside the grid is ignored. JPEG noise is tolerated.
- **Small clean pixel images** of at most 100×100 pixels, where one image pixel is one canvas pixel.

How colours are handled:

- White, transparent and empty cells become **White** (colour `e`), never "no colour", so an uploaded picture has no blank pixels and its background is white. Because white counts as a colour, an all-white row at the bottom is part of the code.
- Every other colour is mapped to the closest of the 25 palette colours. Each distinct colour in the source gets its own palette colour where possible, so a two-tone green stays two-tone. The result can still differ visibly from the source (for example a mid blue may become sky blue), which is why the result is shown on the canvas before saving.

Uploading replaces the current drawing and clears any loaded game code. Images over 40 megapixels, or large images with no detectable grid, are rejected with a message.

`uploaded_images.sql` contains two pictures converted this way (a cactus and a pirate); it can be loaded like `sample_images.sql`. It uses `REPLACE INTO`, so running it again overwrites only those two ids.

## The pixel code format

A picture is described by one line per row. Each line is a list of runs written `<count><colour>`, separated by spaces, and every line covers the full width of the canvas. Blank rows at the bottom are omitted; blank rows in the middle are kept.

```
5- 3f 4- 3f 5-      5 empty, 3 red, 4 empty, 3 red, 5 empty  (a 20-pixel row)
20-                 a completely empty row
```

Colours are single letters, `-` meaning no colour:

| | | | | |
|---|---|---|---|---|
| `a` Black `#000000` | `b` Dark gray `#595959` | `c` Gray `#a6a6a6` | `d` Light gray `#d9d9d9` | `e` White `#ffffff` |
| `f` Red `#ff0000` | `g` Dark red `#8b0000` | `h` Orange `#ff8000` | `i` Yellow `#ffd800` | `j` Lime `#80ff00` |
| `k` Green `#00a650` | `l` Dark green `#006400` | `m` Teal `#008080` | `n` Cyan `#00ffff` | `o` Sky blue `#87ceeb` |
| `p` Blue `#0000ff` | `q` Navy `#000080` | `r` Violet `#7f00ff` | `s` Purple `#800080` | `t` Magenta `#ff00ff` |
| `u` Pink `#ff8fb8` | `v` Brown `#8b4513` | `w` Tan `#d2b48c` | `x` Peach `#ffcba4` | `y` Salmon `#fa8072` |

In the database, rows are separated by a newline (`CHAR(10)`).

### Table

```sql
CREATE TABLE pixel_art (
    id INT UNSIGNED NOT NULL PRIMARY KEY,      -- random six-digit code, 100000-999999
    width TINYINT UNSIGNED NOT NULL,
    height TINYINT UNSIGNED NOT NULL,
    pixel_code MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

The saved-work table is created automatically too:

```sql
CREATE TABLE pixel_sessions (
    code INT UNSIGNED NOT NULL PRIMARY KEY,    -- random eight-digit code, 10000000-99999999
    picture_id INT UNSIGNED NULL,              -- the picture being copied (NULL = freehand)
    width TINYINT UNSIGNED NOT NULL,
    height TINYINT UNSIGNED NOT NULL,
    work_px MEDIUMTEXT NOT NULL,               -- the player's canvas, one character per pixel
    color TINYINT NULL,                        -- their selected pen colour
    game_code MEDIUMTEXT NULL,                 -- snapshot of the code being copied
    game_w TINYINT UNSIGNED NULL,
    game_h TINYINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

The picture's code is copied into the saved work, so it can still be restored after the picture itself is deleted from the gallery.

## How it works

The whole app is `index.php`: PHP serves the page and a few JSON endpoints, and the JavaScript does all the drawing.

| Endpoint (`POST ?api=…`) | Who | Purpose |
|---|---|---|
| `save` | everyone | Background autosave of the session state (option toggles are only accepted from the boss; `lock` also ends the boss session) |
| `auth` | everyone | Check the boss code and unlock the boss panel |
| `boss-save` | boss | Store the pixel code in MySQL, return the new id |
| `load` | everyone | Look up an id, reset the canvas to a blank one at that resolution, and return the code |
| `work-save` | everyone | Save or overwrite the player's work; returns their 8-digit code (created on the first save of a picture) |
| `restore` | everyone | Restore saved work from its 8-digit code |
| `newwork` | everyone | Forget the current saved-work code (the canvas now holds a different picture) |
| `sessions` | boss | List the saved work (newest 200) with previews and progress |
| `session-delete` / `session-clear` | boss | Delete one saved work / all saved work |
| `gallery` | boss | List the stored pictures (newest 200) with their codes |
| `delete` | boss | Delete one stored picture by id |

Session contents: resolution, artwork (one character per pixel), selected colour, toggle values, the loaded game code, the player's saved-work code and the boss flag.

## Security notes

- The boss code is checked on the server, never in the browser. Keep `ww_config.php` out of version control (for example add it to `.gitignore` and commit a sample copy instead) and use a strong code.
- Wrong boss codes and wrong game codes are rate-limited (5 and 10 misses in a row, then a one-minute block). The limit is stored in the session, so it slows guessing but a determined attacker who discards cookies can bypass it.
- Saved-work codes work like passwords for that work: anyone who has the code can open it and overwrite it. They are eight digits, and wrong picture/work codes share the same rate limit.
- Six-digit ids are not secrets: anyone who guesses or is given a code can load that picture's code. Listing and deleting pictures (the gallery) is boss-only and checked on the server.
- All database access uses prepared statements; the table name from the config is validated before use.
- Serve over HTTPS in production so the boss code and session cookie are not sent in clear text.

## Project layout

```
index.php            the application (PHP + HTML + CSS + JavaScript)
ww_config.php        database and boss-code settings
sample_images.sql    table definition and 20 sample pictures
uploaded_images.sql  two more pictures (cactus, pirate) converted from uploaded images
```

## Roadmap

Ideas not built yet: saving or downloading artwork as an image, more tools beyond the pen, paging through more than 200 gallery pictures, a way to clear a loaded game without using the boss toggle, and manual crop/grid-size controls for uploaded images the automatic detection can't read.

## License

No license has been chosen yet. Add a `LICENSE` file before publishing if you want others to reuse the code.
