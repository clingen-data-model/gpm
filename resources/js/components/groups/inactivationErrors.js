// Presentation only: the server remains responsible for validation and messages.
const fields = {
  group_name: [0, 'Expert Panel Name'], affiliation_id: [0, 'Affiliation ID'], parent_name: [0, 'Parent group'], parent_group_id: [0, 'Parent group'],
  liaisons: [0, 'EP Grant Liaisons'], liaison: [0, 'EP Grant Liaisons'], request_date: [0, 'Date of request'],
  transfer_planned: [1, 'Transfer plans'], receiving_group_id: [1, 'Receiving Expert Panel'], receiving_name: [1, 'Receiving Expert Panel Name'],
  receiving_affiliation_id: [1, 'Receiving Affiliation ID'], receiving_parent_name: [1, 'Receiving parent group'], receiving_parent_group_id: [1, 'Receiving parent group'], receiving_parent_type: [1, 'Receiving parent group'],
  receiving_liaisons: [1, 'Receiving EP Grant Liaisons'], transfer_discussion_date: [1, 'Date of transfer discussion'], transfer_attestation: [1, 'Transfer acknowledgment'], no_transfer_attestation: [1, 'No-transfer acknowledgment'],
  public_text: [2, 'Public-facing Explanation'], materials_access: [3, 'Access arrangements or links'],
  file: [4, 'Final curation report'], final_report: [4, 'Final curation report'], documents: [4, 'Final curation report'],
  publications: [5, 'Publication list'], publications_acknowledged: [5, 'Publication acknowledgment'], legacy_publications: [5, 'Previously saved publications'],
  continuing_members: [6, 'Members interested in additional opportunities'],
};
export function inactivationError(field, sections) {
  const parts = field.replace(/^answers\./, '').split('.');
  const [section, label] = fields[parts[0]] || [null, ({ version: 'Request version', request: 'Request', comment: 'Review comment', decision: 'Review decision' })[parts[0]] || 'Request information'];
  const details = parts.slice(1).map(part => /^\d+$/.test(part) ? `#${Number(part) + 1}` : ({ member_id: 'GPM member', person_id: 'Contact', pmc_compliant: 'PMC compliant', publication_id: 'Publication', publication_ids: 'Publications', first_name: 'First name', last_name: 'Last name' })[part] || part.replaceAll('_', ' '));
  return { section, root: parts[0], label: `${section === null ? '' : `${sections[section]} — `}${label}${details.length ? ` — ${details.join(' / ')}` : ''}` };
}
