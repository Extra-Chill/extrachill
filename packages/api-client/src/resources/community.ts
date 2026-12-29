import { BaseResource } from './base';
import type {
  CommunityDraft,
  TaxonomyCountsResponse,
} from '../types';

export class CommunityResource extends BaseResource {
  getDrafts(): Promise<CommunityDraft[]> {
    return this.get('extrachill/v1/community/drafts');
  }

  saveDraft(data: { title: string; content: string; forum_id: number }): Promise<CommunityDraft> {
    return this.post('extrachill/v1/community/drafts', data as Record<string, unknown>);
  }

  deleteDraft(draftId: number): Promise<void> {
    return this.del('extrachill/v1/community/drafts', { id: draftId });
  }

  taxonomyCounts(): Promise<TaxonomyCountsResponse> {
    return this.get('extrachill/v1/community/taxonomy-counts');
  }
}
