import "server-only";
import { publicGet } from "./backend-api";

/**
 * Public People data for the website, read from the Laravel API (published records only).
 * Administrator reads and saves go through /api/admin/people/*, which is forwarded to Laravel.
 */
export type PeopleStatus = "draft" | "published" | "unpublished" | "archived";
export type PeopleResource = "musicians" | "instrument-groups" | "instruments" | "leadership" | "alumni" | "contributors";
export type PeopleRevision = {
  id: string;
  revisionNumber: number;
  snapshot: Record<string, unknown>;
  status: string | null;
  createdAt: string;
};

const slugPattern = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;

export type PublicMusicianProfile = {
  id: string;
  firstName: string;
  lastName: string;
  displayName: string;
  musicalRole: string;
  profileSlug: string;
  biography: string;
  portraitAltText: string;
  portraitPath: string | null;
  imageCredit: string;
  status?: PeopleStatus;
  reviewRequired?: boolean;
  reviewReason?: string;
  instruments: Array<{
    id: string;
    name: string;
    slug: string;
    groupId: string;
    groupName: string;
    groupSlug: string;
    groupOrder: number;
    displayOrder: number;
    status?: string;
    reviewRequired?: boolean;
    reviewReason?: string;
  }>;
  leadership: Array<{
    id: string;
    title: string;
    musicalRole: string;
    description: string;
    displayOrder: number;
    status?: PeopleStatus;
    reviewRequired?: boolean;
    reviewReason?: string;
  }>;
};

export type PublicLeadershipDirectoryEntry = {
  id: string;
  displayName: string;
  profileSlug: string;
  biography: string;
  portraitAltText: string;
  portraitPath: string | null;
  imageCredit: string;
  assignments: Array<{
    id: string;
    title: string;
    musicalRole: string;
    description: string;
    displayOrder: number;
  }>;
};

export type AdminLeadershipPreviewRecord = {
  id: string;
  musicianId: string;
  musicianName: string;
  profileSlug: string;
  title: string;
  musicalRole: string;
  description: string;
  active: boolean;
  status: PeopleStatus;
  reviewRequired: boolean;
  reviewReason: string;
  displayOrder: number;
  instruments: string;
  musicianStatus: PeopleStatus;
  musicianActive: boolean;
  musicianReviewRequired: boolean;
  musicianReviewReason: string;
  musicianBiography: string;
  musicianPortraitPath: string | null;
  musicianPortraitAltText: string;
  musicianImageCredit: string;
  portraitSelected: boolean;
  portraitStatus: string | null;
  portraitPermissionStatus: string | null;
};

export function isPeopleResource(value: string): value is PeopleResource {
  return ["musicians", "instrument-groups", "instruments", "leadership", "alumni", "contributors"].includes(value);
}

/** Published records of one People resource. Throws if the backend cannot be reached. */
export async function listPeopleRecords(resource: PeopleResource, publicOnly: true = true): Promise<unknown[]> {
  void publicOnly;
  const result = await publicGet<{ items: unknown[] }>(`/api/public/people/${resource}`);
  return result?.items ?? [];
}

export async function readPublicPeople(resource: PeopleResource) {
  return listPeopleRecords(resource, true);
}

export async function listPublicLeadershipDirectory(): Promise<PublicLeadershipDirectoryEntry[]> {
  const result = await publicGet<{ items: PublicLeadershipDirectoryEntry[] }>("/api/public/people/leadership-directory");
  return result?.items ?? [];
}

export async function getPublicMusicianProfile(profileSlug: string): Promise<PublicMusicianProfile | null> {
  if (!slugPattern.test(profileSlug)) return null;
  return publicGet<PublicMusicianProfile>(`/api/public/people/musicians/${profileSlug}`);
}
