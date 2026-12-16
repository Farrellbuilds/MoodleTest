# AI usage

I built this project with Claude Code, Anthropic's coding assistant that runs in the terminal.

## Who did what

Claude Code wrote the code, the tests and the commits. I made every behaviour decision, gave it test cases in plain
words, reviewed each part before we moved on, and asked why about anything I couldn't explain.

## Where AI helped most

Claude listed awkward inputs I wouldn't have thought of, like the invisible bytes Excel puts at the start of a
file, non-breaking spaces, line breaks inside quoted values and the hour that daylight saving skips, and turned
each one into a test. It wrote the SQL behind the temporary staging table that keeps memory flat for 200,000 rows,
along with the duplicate checks, the comparison with the database, the removals and the lock. It also wrote the MCP
server, which I had never built before, and the React page.

## Where AI was wrong about daylight saving

On 4 April 2027 Auckland's clocks go back from 03:00 to 02:00, so `2027-04-04T02:30:00` happens twice, and the file
doesn't say which one is meant. Claude said "taking the first occurrence is the common convention" and recommended
letting PHP decide. When we ran it, PHP picked the second one, so Claude's description was wrong, and nothing in
the file said which one the source system meant anyway. We switched to rejecting these times as `bad_date` unless
an offset says which one, and I checked each test's expected result by running PHP myself. What I took from it is
that "the usual convention" doesn't tell me what the code really does, so I should run it and see.

## Other mistakes

- Claude said a broken email would only affect its own row, but when I tried a file with only `anna@@example.com, MATH101`, it would have deleted every MATH101 enrolment. That is where the pause rule came from.
- Claude recommended suspending removed enrolments instead of deleting them, but I pushed back, because every stored value comes from the file, so the next correct file rebuilds a deleted one.
- Claude said its capitalisation rule leaves proper names alone, but when I tested `van der berg`, it came out as `Van Der Berg`.
