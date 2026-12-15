import type { Action } from '../api';
import { ACTION_LABELS } from '../format';

/** The word carries the meaning; the colour only helps scanning. */
export function ActionBadge({ action }: { action: Action }) {
  return <span className={`badge badge-${action}`}>{ACTION_LABELS[action]}</span>;
}
