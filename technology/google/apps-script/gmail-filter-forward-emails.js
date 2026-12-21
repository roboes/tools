// Google Apps Script - Automatically forwards Gmail emails from specified senders, applies a label, and ensures they are not marked as spam
// Last update: 2026-12-21

// https://script.google.com → New project →
//
// - Services
//   Editor → Services → Add a service → Gmail API
//
// - Properties
//   Run setScriptProperties() once to initialise all properties, then fill in real values.
/*
function setScriptProperties() {
  PropertiesService.getScriptProperties().setProperties({
    forwardingEmailTo: 'mail_to@email.com',
    sendersEmailFrom: JSON.stringify(['email_from@email.com']),
    labelName: 'Label Name' // For a nested label use the full path, e.g. 'Parent/Child'
  });
  Logger.log('Script properties set.');
}
*/
// - Schedule trigger (every 30 min):
// - Triggers → Add Trigger →
// -- Choose which function to run: forwardNewEmails
// -- Choose which deployment should run: Head
// -- Select event source: Time-driven
// -- Select type of time based trigger: Minutes timer
// -- Select minute interval: Every 30 minutes

// ======
// Config
// ======
// Read properties inside forwardNewEmails() so edits apply without waiting for a cold start.

function forwardNewEmails() {
  var props = PropertiesService.getScriptProperties();
  var config = props.getProperties();
  var senders = JSON.parse(config.sendersEmailFrom || '[]');
  var startTime = Date.now();
  // On the first run, start from now (not from 1970)
  var lastRun = Number(props.getProperty('lastRun')) || startTime;

  // Load recently forwarded message IDs to prevent duplicates across lookback runs
  var forwardedIds = JSON.parse(props.getProperty('forwardedIds') || '[]');
  var forwardedSet = {};
  for (var k = 0; k < forwardedIds.length; k++) {
    forwardedSet[forwardedIds[k]] = true;
  }

  // Get or create the label once, before anything is forwarded
  var label = GmailApp.getUserLabelByName(config.labelName) || GmailApp.createLabel(config.labelName);

  // In searches, spaces and slashes in label names are written as hyphens
  var labelQuery = config.labelName.replace(/[ \/]/g, '-');
  var senderQuery = senders
    .map(function (s) {
      return '"' + String(s).replace(/"/g, '') + '"';
    })
    .join(' OR ');
  var afterSeconds = Math.max(0, Math.floor(lastRun / 1000) - 60);
  var query = 'in:anywhere -in:trash from:(' + senderQuery + ') has:attachment after:' + afterSeconds + ' -label:' + labelQuery;
  Logger.log('Search query: ' + query);

  var threads = GmailApp.search(query);
  Logger.log('Number of threads found: ' + threads.length);

  var forwardedCount = 0;
  var forwardedFrom = [];

  for (var i = 0; i < threads.length; i++) {
    var thread = threads[i];
    var messages = thread.getMessages();

    for (var j = 0; j < messages.length; j++) {
      var message = messages[j];
      var msgId = message.getId();
      var from = message.getFrom().toLowerCase();
      var fromMatches = senders.some(function (s) {
        return from.indexOf(s.toLowerCase()) !== -1;
      });

      // Only forward a new message, from a listed sender, with an attachment
      if (!forwardedSet[msgId] && fromMatches && message.getDate().getTime() >= lastRun - 60000 && message.getAttachments().length > 0) {
        message.forward(config.forwardingEmailTo);
        thread.moveToInbox(); // Removes Spam/Trash state first
        thread.addLabel(label);
        forwardedSet[msgId] = true;
        forwardedIds.push(msgId);
        forwardedCount++;
        forwardedFrom.push(message.getFrom());
        Logger.log('Forwarded and labelled: ' + message.getSubject() + ' (from: ' + message.getFrom() + ')');
        break; // One forward per thread
      }
    }
  }

  // Keep the stored ID list bounded (PropertiesService has a ~9 KB per-value limit)
  if (forwardedIds.length > 200) {
    forwardedIds = forwardedIds.slice(forwardedIds.length - 200);
  }
  props.setProperty('forwardedIds', JSON.stringify(forwardedIds));

  Logger.log('Emails forwarded: ' + forwardedCount + (forwardedFrom.length ? ' (from: ' + forwardedFrom.join(', ') + ')' : ''));

  // Save the start time, so mail arriving during this run isn't missed
  props.setProperty('lastRun', String(startTime));
}
