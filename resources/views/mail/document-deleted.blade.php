<!DOCTYPE html>
<html lang="en">
<body style="font-family: sans-serif; color: #212529;">
    <h2 style="margin: 0 0 16px;">Document deleted</h2>
    <p>The document <strong>{{ $name }}</strong> was removed from Documents Safe.</p>
    <table cellpadding="6" cellspacing="0" style="border-collapse: collapse;">
        <tr><td><strong>Reason</strong></td><td>{{ $reason }}</td></tr>
        <tr><td><strong>Uploaded</strong></td><td>{{ $uploadedAt }}</td></tr>
        <tr><td><strong>Deleted</strong></td><td>{{ $deletedAt }}</td></tr>
        <tr><td><strong>Document ID</strong></td><td>{{ $documentId }}</td></tr>
        <tr><td><strong>Event ID</strong></td><td>{{ $eventId }}</td></tr>
    </table>
</body>
</html>
