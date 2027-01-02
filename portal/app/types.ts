export interface WireMedia {
  id?: number;
  public_id: string;
  caption: string;
  kind: string;
  credit?: string;
  dur?: string;
  thumb_url?: string | null;
  preview_url?: string | null;
}

export interface WireStory {
  id: number | string;
  public_id: string;
  headline: string;
  sub_head?: string;
  brief: string;
  body_html?: string;
  category: string;
  language: string;
  published_at: string;
  status: string;
  is_breaking: boolean;
  is_corrected?: boolean;
  corrected_at?: string | null;
  tags: string[];
  caps: string[];
  media?: WireMedia[];
  has_video?: boolean;
  ex?: 'you' | 'other' | null;
  mins?: number;
  from_archive?: boolean;
}

export interface ClientContext {
  name: string;
  initials: string;
  tier?: string | null;
  renews_at?: string | null;
  stories_quota: number;
  stories_used: number;
  media_quota: number;
  media_used: number;
  userName?: string;
  userEmail?: string;
}

export type PortalTab = "wire" | "packs" | "photos";

export type WireViewMode = "cards" | "grid" | "table";

export type OmniScope = "all" | "headline" | "tags" | "captions";

export interface RecentDownload {
  label: string;
  time: string;
}

export interface LightboxItem {
  type: "photo" | "video";
  grad: string;
  cap: string;
  i?: number;
  publicId?: string;
  thumb_url?: string | null;
  preview_url?: string | null;
}

export interface LightboxState {
  open: boolean;
  storyId?: number | string;
  items: LightboxItem[];
  index: number;
}

export type PortalLoginUserInfo =
  | ClientContext
  | {
      name?: string;
      email?: string;
      client?: { name?: string; initials?: string };
    }
  | null;

export interface SavedSearch {
  name: string;
  q: string;
}

export interface PortalContextData {
  client: ClientContext;
  saved_searches: SavedSearch[];
  features?: {
    ftp_delivery?: boolean;
  };
}

export interface MediaLibraryItem {
  id: string;
  src: 'unb' | 'ap';
  type: 'photo' | 'video';
  grad: string;
  cap: string;
  credit: string;
  by: string;
  date: string;
  d: number;
  loc: string;
  dim: string;
  ent: 'inc' | 'addon' | 'lock' | 'ex' | 'emb';
  cat: string;
  thumb_url?: string | null;
  preview_url?: string | null;
  story_public_id?: string | null;
  story_headline?: string | null;
  download_count?: number;
}

export interface GalleryItem {
  id: string;
  title: string;
  n: number;
  grad: string;
  story: string;
  storyTitle: string;
  caps: string[];
}

export interface CollectionItem {
  id: string;
  name: string;
  n: number;
  grad: string;
  kw: string;
}

export interface TrendingItem {
  cap: string;
  dl: number;
}

export interface StreamPhotoItem {
  id: string;
  cap: string;
  by: string;
  loc: string;
  date: string;
  grad: string;
  story: string | null;
  kw: string;
}
