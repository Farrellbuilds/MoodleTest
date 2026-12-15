// Plain-language text for the page. Kept apart from the components so Vitest can check it.
// The wording follows the CLI's text output (src/Cli/TextOutput.php).

import type { Action, Pause, Row, Summary } from './types';

/** Why a row has its action and reason, or what will change. Empty when there is nothing to add. */
export function rowDetails(row: Row): string {
  if (row.errors.length > 0) {
    return row.errors.map((error) => error.message).join('; ');
  }

  if (row.changes.length > 0) {
    if (row.changes.length === 1 && row.changes[0].column === 'source_updated_at') {
      return 'only source_updated_at changed';
    }

    return row.changes.map((change) => `${change.column}: ${change.old ?? '(empty)'} → ${change.new ?? '(empty)'}`).join('; ');
  }

  switch (row.reason) {
    case 'role_conflict_in_file':
      return 'the file gives this person more than one role in this course';
    case 'duplicate_in_file':
      return 'an earlier row has the same email and course';
    case 'stale_source':
      return 'older than the data already kept for this enrolment';
    default:
      return '';
  }
}

const MAX_LINES_SHOWN = 10;

export function pauseText(pause: Pause): string {
  const count = pause.lines.length;
  const rows = count === 1 ? '1 row' : `${count} rows`;
  const lines =
    (count === 1 ? 'line ' : 'lines ') +
    pause.lines.slice(0, MAX_LINES_SHOWN).join(', ') +
    (count > MAX_LINES_SHOWN ? ` and ${count - MAX_LINES_SHOWN} more` : '');

  if (pause.course_code === null && pause.email === null) {
    return `All removals paused: ${rows} with a broken email and no course could not be imported (${lines})`;
  }

  if (pause.course_code !== null) {
    return `Removals in ${pause.course_code} paused: ${rows} could not be imported (${lines})`;
  }

  return `Removals for ${pause.email} paused in every course: ${rows} with no course could not be imported (${lines})`;
}

function plural(count: number, one: string, many: string): string {
  return `${count} ${count === 1 ? one : many}`;
}

/** The question in the confirm box before Apply: says exactly what will be written and deleted. */
export function applyQuestion(summary: Summary): string {
  const writes = [
    plural(summary.counts.create, 'create', 'creates'),
    plural(summary.counts.update, 'update', 'updates'),
    plural(summary.removal_count, 'removal', 'removals'),
  ];
  const notImported = summary.counts.skip + summary.counts.conflict;

  return (
    `Apply ${writes.join(', ')} to the database?` +
    (notImported > 0 ? `\n${plural(notImported, 'row is', 'rows are')} not imported (skip or conflict).` : '')
  );
}

export function countsText(counts: Record<Action, number>): string {
  return (Object.entries(counts) as [Action, number][]).map(([action, count]) => `${count} ${action}`).join(', ');
}
