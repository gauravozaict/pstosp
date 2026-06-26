<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Privacy Policy - {{ config('app.name') }}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 800px; margin: 0 auto; padding: 2rem; line-height: 1.6; color: #333; }
        h1 { color: #1a1a1a; border-bottom: 2px solid #eee; padding-bottom: .5rem; }
        h2 { color: #2c2c2c; margin-top: 2rem; }
        p, li { color: #555; }
        footer { margin-top: 3rem; padding-top: 1rem; border-top: 1px solid #eee; font-size: .875rem; color: #888; }
    </style>
</head>
<body>
    <h1>Privacy Policy</h1>
    <p><strong>Last updated:</strong> {{ date('F j, Y') }}</p>

    <p>{{ config('app.name') }} ("we," "our," or "us") is committed to protecting your privacy. This Privacy Policy explains how we collect, use, and safeguard your information when you use our PrestaShop-to-Shopify migration application.</p>

    <h2>1. Information We Collect</h2>
    <ul>
        <li><strong>Shopify Store Information:</strong> Store domain, access token (encrypted), and store locale when you install our app.</li>
        <li><strong>PrestaShop Connection Information:</strong> Store URL and API key (encrypted) that you provide to configure the migration.</li>
        <li><strong>Migration Data:</strong> Product, customer, order, and URL redirect data from your PrestaShop store during the migration process.</li>
        <li><strong>Webhook Events:</strong> We receive Shopify webhook events for compliance purposes (customer data requests, redaction requests, store redaction).</li>
    </ul>

    <h2>2. How We Use Your Information</h2>
    <ul>
        <li>To facilitate the migration of data from PrestaShop to Shopify.</li>
        <li>To provide customer support and troubleshoot issues.</li>
        <li>To comply with legal obligations (e.g., GDPR data deletion requests).</li>
        <li>To improve our application and user experience.</li>
    </ul>

    <h2>3. Data Storage and Security</h2>
    <p>All sensitive credentials (Shopify access tokens, PrestaShop API keys) are encrypted at rest using AES-256-CBC encryption via Laravel's encrypted casting. Data is stored securely and is only accessible by your store and our application.</p>

    <h2>4. Data Retention</h2>
    <p>We retain your migration data for as long as your store has our app installed. Upon app uninstallation or upon your request, we delete all associated data within 30 days.</p>

    <h2>5. Data Deletion (GDPR)</h2>
    <p>If you request deletion of your data, or if Shopify sends a redaction webhook, we will permanently delete all data associated with your store, including migration records, connection details, and cached data.</p>

    <h2>6. Third-Party Services</h2>
    <p>Our application interacts with the Shopify API and PrestaShop API using the credentials you provide. We do not share your data with any other third parties.</p>

    <h2>7. Contact Us</h2>
    <p>If you have any questions about this Privacy Policy, please contact us at <a href="mailto:{{ config('shopify.support_email', 'support@example.com') }}">{{ config('shopify.support_email', 'support@example.com') }}</a>.</p>

    <footer>
        <p>&copy; {{ date('Y') }} {{ config('app.name') }}. All rights reserved.</p>
    </footer>
</body>
</html>
