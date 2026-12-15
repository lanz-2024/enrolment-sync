# AI usage

I used Claude Code for this project. It wrote most of the design, nearly all of the code and tests, and the first drafts of these documents. The commits carry a `Co-Authored-By` line for that reason.

## How the work was split

I decided what to do about the hidden instructions in the challenge files (leave them out and report them), to include the optional MCP server, and how to publish and test the project.

Claude turned the brief into a written specification. Separate Claude sessions then built the PHP side and the web UI from it, and another one reviewed the code, ran the tests and tried the finished application from a fresh clone.

## Where AI output was wrong

### UTF-16 files lost rows without an error

Some systems export UTF-16. The first design converted those files with PHP's `convert.iconv` stream filter, which is the short way to do it.

That filter stops at the first malformed character and gives only a PHP warning. In a trial with one bad character, 754 of 3,000 lines were read. Here that is worse than an incomplete import: the file is the source of truth, so everyone after the bad character would have counted as missing, and their enrolments would have been deleted.

It was noticed by feeding the filter a deliberately broken character before building on it. The reader now converts in chunks with `mbstring`, which replaces the bad character and carries on. `testAMalformedUtf16CharacterDoesNotLoseTheRowsAfterIt` covers it.

### A stray quote could join rows into one valid row

A quote that is opened and never properly closed makes a CSV parser read several lines as one row. The code looked for this by counting fields, but the count can come out right by accident. In a test, three rows became one "valid" update, and the two swallowed enrolments would have been deleted.

The test for this case failed on its first run, and the first fix looked for text directly after a closing quote. That was not enough. A review by a separate Claude session later built a file where the quote closed neatly at the end of a line, and two rows disappeared without a message. A record that spans several lines is now also rejected when one of its lines looks like a row of its own, and the import deletes nothing.

### The wrong half of a repeated hour

The specification assumed that PHP reads an ambiguous time, such as 02:30 on the night daylight saving ends, as the first of the two. PHP uses the second. A failing test showed it. The behaviour stayed, and the test and [DECISIONS.md](DECISIONS.md) now say which one is used.

### A security fix that was slow enough to be a problem

The code that makes `rejects.csv` safe to open in a spreadsheet first checked only the start of each cell. The regular expression that replaced it took 34 seconds on a single cell containing 200,000 tabs. Automated reviews of the commits found both problems, and each has a test.

## What I take from it

The mistakes that mattered were in cases the sample file does not contain, and the code looked reasonable in each of them. Tests with broken input and automated reviews found them.
