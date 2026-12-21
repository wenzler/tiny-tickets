import { badgeDescriptor } from './helpers.js';

const AUDIENCE = {
  internal: { label: 'Agents only', tone: 'secondary', icon: 'bi-shield-lock' },
  end_user: { label: 'End user', tone: 'success', icon: 'bi-people' },
};

export function knowledgeAudience(article) {
  return article?.audience === 'end_user' ? 'end_user' : 'internal';
}

export function knowledgeAudienceBadge(article) {
  const audience = knowledgeAudience(article);
  const def = AUDIENCE[audience];
  return badgeDescriptor({ label: def.label, labelKey: `domain.knowledge.audience.${audience}`, tone: def.tone, icon: def.icon });
}


const STATUS_TONES = { published: 'success', archived: 'secondary', in_review: 'warning', draft: 'info' };

export function knowledgeStatusBadge(status) {
  const key = String(status || 'draft');
  return badgeDescriptor({
    label: key.replace(/_/g, ' '),
    labelKey: `domain.knowledge.status.${key}`,
    tone: STATUS_TONES[key] || 'info',
    icon: 'bi-journal-bookmark',
  });
}
