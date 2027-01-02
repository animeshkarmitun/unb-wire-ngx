export interface StoryLabels {
  back: string;
  published: string;
  breaking: string;
  corrected: string;
  copyText: string;
  copied: string;
  downloadWord: string;
  downloadXml: string;
  attachedMedia: string;
  download: string;
}

const EN: StoryLabels = {
  back: "Back to wire feed",
  published: "Published",
  breaking: "BREAKING",
  corrected: "CORRECTED",
  copyText: "Copy text",
  copied: "Text copied",
  downloadWord: "Download Word",
  downloadXml: "Download XML",
  attachedMedia: "Attached wire media",
  download: "Download",
};

const BN: StoryLabels = {
  back: "ওয়্যার ফিডে ফিরে যান",
  published: "প্রকাশিত",
  breaking: "ব্রেকিং",
  corrected: "সংশোধিত",
  copyText: "টেক্সট কপি করুন",
  copied: "টেক্সট কপি হয়েছে",
  downloadWord: "ওয়ার্ড ডাউনলোড",
  downloadXml: "XML ডাউনলোড",
  attachedMedia: "সংযুক্ত মিডিয়া",
  download: "ডাউনলোড",
};

export function storyLabels(language?: string): StoryLabels {
  return language === "bn" ? BN : EN;
}
