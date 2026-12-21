# Release Notes for Blitz

## 6.0.0-beta.1 - Unreleased


> [!IMPORTANT]
> Read the [Blitz 6 upgrade guide](UPGRADE.md) before upgrading.

- The Yii Cache Storage setting has been replaced by Redis Storage and Database Storage.
- Blitz now uses Craft’s cache tags when it can’t replay an element query. For example, saving an entry can refresh a page that displays a count of entries in the same section, even when the count stays the same.
- Removed field-level tracking, which is not possible as of Craft 6.
