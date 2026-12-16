# AI usage

I built this project with Claude Code (Anthropic's coding assistant in the terminal).

## Who did what

- **Claude Code wrote the code, the tests and the commits.**
- **I made every behaviour decision.** Each rule in [DECISIONS.md](DECISIONS.md) was put to me as a question,
  usually with an example file and the options, and I chose. When Claude made a choice without asking,
  I reviewed it afterwards (the last section of DECISIONS.md).
- **I tested edge cases myself** and gave Claude test cases in plain words (an input, and the action and reason
  I expected). Several of the rules in DECISIONS.md come from cases I tried.
- **I reviewed each part as it was built** before moving on, and asked "why" about anything I could not explain.

## Where AI helped most

- **Parsing and checking rows:** listing the awkward inputs (BOM, NBSP, zero-width characters, quoted line breaks,
  daylight saving gaps and overlaps) and turning each into a test.
- **SQL:** the temporary staging table, the in-file checks, the comparison with the database, the removals
  and the advisory lock. This is what keeps memory flat for 200,000 rows.
- **CLI and API:** argument handling, exact JSON output, error messages and status codes.
- **MCP:** I had never written an MCP server. Claude wrote the JSON-RPC server and the preview token,
  and explained how MCP works.
- **Web page:** the React and TypeScript page, and a side-by-side mock-up that helped me choose the row colours.
- **Performance:** the 200,000-row generator, and finding that writing output line by line was slow when the
  project folder is shared from Windows into Docker (59 s, down to 15 s with an output buffer).

## Where AI was wrong: the daylight saving overlap

On 4 April 2027, Auckland's clocks go back from 03:00 to 02:00, so `2027-04-04T02:30:00` happens twice:
first at +13:00, then at +12:00. The file gives no offset, so which one is meant?

Claude said that "taking the first occurrence is the common convention", which made it sound as if that is
what PHP does, and recommended accepting PHP's choice.

**How I noticed:** we ran PHP on that exact time. `DateTimeImmutable` picked the **second** occurrence (+12:00),
not the first. So PHP's choice was not what Claude had described, and nothing in the file told us which one
the source system meant.

**What changed:** Claude then recommended rejecting it, and I agreed. A time in the overlap with no offset is now
`bad_date`, because accepting it would mean guessing. A time with an offset (`+13:00` or `+12:00`) is accepted,
because the offset says which one is meant (see "Dates in Auckland time, and daylight saving" in DECISIONS.md). Every case is a test, and each expected
result was checked by running PHP, not taken from Claude's explanation.

**What I learned:** an AI's "this is the usual convention" is not the same as "this is what the code does".
Run it.

## Other mistakes

- **A broken email row.** Claude said a row with a broken email would only affect that person.
  I tried my own case, a file holding only `anna@@example.com, MATH101`. With no other MATH101 rows in the file,
  it would have deleted every MATH101 enrolment. This led to the pause rule (see "A broken row pauses removals" in DECISIONS.md).
- **Suspend or delete.** Claude recommended suspending removed enrolments because "a wrong delete can't be undone",
  copying Moodle's reasoning (grades depend on enrolments). I questioned it: here every field comes from the file,
  so the next correct file rebuilds a deleted row. We use a real delete (see "Which missing enrolments are removed, and how" in DECISIONS.md).
- **Capitalisation.** Claude said its rule "leaves properly typed names alone". I tested `van der berg`
  and got `Van Der Berg`. The rule stays, and this is listed as a known limitation.
- **Choices made without asking.** My build plan said that `file_line` does not count the header, written as my
  decision, but I was never asked. It made "Go to line" open the wrong row, so I changed it (see "Line numbers" in DECISIONS.md). Later, Claude made
  18 smaller choices without asking while building the CLI, API, web page and MCP server. I caught it, and we reviewed them one by one; one was changed.
