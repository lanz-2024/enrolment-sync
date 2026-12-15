import { ACTIONS, type PlanSummary, REASONS } from '../api';
import { ACTION_MEANINGS, REASON_LABELS } from '../format';
import { ActionBadge } from './ActionBadge';

export function SummaryTables({ summary }: { summary: PlanSummary }) {
  return (
    <div className="summary">
      <table>
        <caption>Rows by action</caption>
        <thead>
          <tr>
            <th scope="col">Action</th>
            <th scope="col">Rows</th>
            <th scope="col">Meaning</th>
          </tr>
        </thead>
        <tbody>
          {ACTIONS.map((action) => (
            <tr key={action}>
              <th scope="row">
                <ActionBadge action={action} />
              </th>
              <td className="number">{summary.byAction[action]}</td>
              <td>{ACTION_MEANINGS[action]}</td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr>
            <th scope="row">Total</th>
            <td className="number">{summary.total}</td>
            <td />
          </tr>
        </tfoot>
      </table>
      <table>
        <caption>Rows by reason</caption>
        <thead>
          <tr>
            <th scope="col">Reason</th>
            <th scope="col">Rows</th>
          </tr>
        </thead>
        <tbody>
          {REASONS.map((reason) => (
            <tr key={reason}>
              <th scope="row">{REASON_LABELS[reason]}</th>
              <td className="number">{summary.byReason[reason]}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
