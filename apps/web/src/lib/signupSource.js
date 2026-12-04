// Display names for the signup channel / platform the backend classifies
// (App\Support\SignupAttribution::CHANNELS - keep the keys in step).

export const CHANNELS = {
  meta_ads: 'Meta Ads',
  google_ads: 'Google Ads',
  chatgpt_ads: 'ChatGPT Ads',
  paid_other: 'Other paid',
  organic_search: 'Organic search',
  ai_assistant: 'AI assistant',
  social: 'Social (organic)',
  affiliate: 'Affiliate',
  referral: 'Referral site',
  email: 'Email',
  direct: 'Direct / unknown',
}

export const PAID_CHANNELS = ['meta_ads', 'google_ads', 'chatgpt_ads', 'paid_other']

const PLATFORMS = {
  facebook: 'Facebook',
  instagram: 'Instagram',
  threads: 'Threads',
  linkedin: 'LinkedIn',
  x: 'X (Twitter)',
  youtube: 'YouTube',
  tiktok: 'TikTok',
  reddit: 'Reddit',
  hackernews: 'Hacker News',
  producthunt: 'Product Hunt',
  whatsapp: 'WhatsApp',
  telegram: 'Telegram',
  pinterest: 'Pinterest',
  chatgpt: 'ChatGPT',
  perplexity: 'Perplexity',
  claude: 'Claude',
  gemini: 'Gemini',
  copilot: 'Copilot',
  google: 'Google',
  bing: 'Bing',
  duckduckgo: 'DuckDuckGo',
  yahoo: 'Yahoo',
  github: 'GitHub',
}

export function channelLabel(channel) {
  if (!channel) return 'Unknown (before tracking)'
  return CHANNELS[channel] || channel
}

export function platformLabel(platform) {
  if (!platform) return null
  return PLATFORMS[platform] || platform
}

/** "Meta Ads · Instagram", "Social (organic) · LinkedIn", "Direct / unknown". */
export function sourceLabel(channel, platform) {
  const p = platformLabel(platform)
  return p ? `${channelLabel(channel)} · ${p}` : channelLabel(channel)
}
