import { publicGet } from "./backend-api";

export type HomeLink = { title: string; description: string; href: string; icon: string };
export type HomeImage = { src: string; alt: string; position: string; caption: string; credit: string };
export type HomeSection = { id: string; visible: boolean };
export type HomepageContent = {
  version: 1;
  updatedAt: string;
  theme: { purple: string; plum: string; magenta: string; gold: string };
  hero: { eyebrow: string; title: string; accent: string; text: string; button: string; href: string; image: HomeImage; secondaryButton?: string; secondaryHref?: string };
  links: HomeLink[];
  history: { eyebrow: string; title: string; text: string; button: string; href: string };
  feature: { eyebrow: string; title: string; accent: string; text: string; button: string; href: string; image: HomeImage };
  event: { eyebrow: string; title: string; text: string; button: string; href: string };
  news: { eyebrow: string; title: string; text: string; button: string; href: string };
  media: { eyebrow: string; title: string; text: string; items: Array<{ title: string; image: HomeImage; href: string }> };
  sections: HomeSection[];
};
export type HomepageStore = { version: 1; updatedAt: string; draft: HomepageContent; published: HomepageContent };

export const defaultHomepageContent: HomepageContent = {
  version: 1, updatedAt: "2026-11-15T00:00:00.000Z",
  theme: { purple: "#4B0758", plum: "#310333", magenta: "#B20A69", gold: "#F4D000" },
  hero: {
    eyebrow: "Music for Inspiration • Excellence • Impact", title: "Divine Symphony", accent: "Orchestra",
    text: "A shared love of music. A commitment to excellence. A sound that brings people together.",
    button: "Discover DSO", href: "/about", secondaryButton: "Gallery", secondaryHref: "/gallery",
    image: { src: "/images/hero-main-stage.jpg", alt: "Divine Symphony Orchestra performing on stage", position: "50% 42%", caption: "", credit: "" }
  },
  links: [
    { icon: "♬", title: "Our History", description: "A story of growth, dedication and music-making", href: "/history" },
    { icon: "♫", title: "Our Music", description: "Repertoire, performances and recordings", href: "/music" },
    { icon: "▦", title: "Events", description: "Concerts, programmes and appearances", href: "/concerts-and-events" },
    { icon: "♟", title: "Our People", description: "Musicians, leadership and contributors", href: "/people" }
  ],
  history: {
    eyebrow: "Our story, our sound, our purpose", title: "A history shaped by music and people",
    text: "From its beginnings as a small string ensemble in the music ministry of Mountain of Fire and Miracles Ministries, DSO has grown through the commitment of its musicians and the support of its community.",
    button: "Explore our history", href: "/history"
  },
  feature: {
    eyebrow: "The sound of many, the purpose of one", title: "A shared passion.", accent: "A lasting harmony.",
    text: "Divine Symphony Orchestra brings musicians together through the discipline, joy and expressive power of orchestral music.",
    button: "Learn more about DSO", href: "/about",
    image: { src: "/images/hero-brass-section.jpg", alt: "DSO brass and wind musicians performing", position: "50% 50%", caption: "", credit: "" }
  },
  event: {
    eyebrow: "Stay connected", title: "Music brings us together.",
    text: "Explore the orchestra, discover its music and keep up with upcoming activities.",
    button: "Explore events", href: "/concerts-and-events"
  },
  media: { eyebrow: "In performance", title: "Moments through music", text: "Selected photographs and performance highlights from Divine Symphony Orchestra.", items: [] },
  news: { eyebrow: "From the orchestra", title: "News & Stories", text: "Read the latest news, announcements and stories from Divine Symphony Orchestra.", button: "Read news & stories", href: "/news" },
  sections: [
    { id: "hero", visible: true }, { id: "links", visible: true }, { id: "history", visible: true },
    { id: "feature", visible: true }, { id: "event", visible: true }, { id: "media", visible: true }, { id: "news", visible: true }
  ]
};

/** Adds sections introduced after the content was saved. */
function withSectionDefaults(content: HomepageContent): HomepageContent {
  return {
    ...content,
    news: content.news || defaultHomepageContent.news,
    sections: [
      ...content.sections,
      ...defaultHomepageContent.sections.filter(section => !content.sections.some(existing => existing.id === section.id)),
    ],
  };
}

/** Normalises a saved (or missing) homepage store for the admin editor. */
export function normalizeHomepageStore(store: Partial<HomepageStore> | null): HomepageStore {
  return {
    version: 1,
    updatedAt: store?.updatedAt || defaultHomepageContent.updatedAt,
    draft: withSectionDefaults(store?.draft || defaultHomepageContent),
    published: withSectionDefaults(store?.published || defaultHomepageContent),
  };
}

export async function readPublishedHomepage(): Promise<HomepageContent> {
  try {
    return withSectionDefaults((await publicGet<HomepageContent>("/api/public/content/homepage")) || defaultHomepageContent);
  } catch (error) {
    console.error("Homepage content could not be loaded; showing built-in defaults.", (error as Error)?.name);
    return withSectionDefaults(defaultHomepageContent);
  }
}
