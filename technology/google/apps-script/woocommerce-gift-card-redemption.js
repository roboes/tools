// WooCommerce - Gift Card Redemption Google Apps Script
// Last update: 2027-01-01

// Google Sheet (tab "Trainings"; optional tabs "Open" and "Deleted") → Extensions → Apps Script (the script must be bound to this Sheet)
//
// - Services
//   None (only built-in services)
//
// - Properties
//   Run setScriptProperties() once to initialise all properties.
//   Then copy the value of "shared_secret" (Project Settings → Script Properties) to GOOGLE_APPS_SCRIPT_GIFT_CARD_SECRET in wp-config.php.
//   Requests without this secret are rejected (also if "shared_secret" is not set).
/*
function setScriptProperties() {
  PropertiesService.getScriptProperties().setProperties({
    shared_secret: Utilities.getUuid() + Utilities.getUuid(),
  });
  Logger.log('Script properties set.');
}
*/
// - Deploy as web app (required, called by WordPress):
//   Deploy → New deployment → Web app
//   Execute as: Me | Who has access: Anyone
//   Copy the web app URL → GOOGLE_APPS_SCRIPT_GIFT_CARD in wp-config.php
//   After code changes: Deploy → Manage deployments → Edit → Version: New version (the web app URL stays the same)
//
// - Triggers
//   None (WordPress calls the web app)

// ======
// Config
// ======
const config = PropertiesService.getScriptProperties().getProperties();

// Rejects requests without the correct shared secret, and all requests if the "shared_secret" Script Property is not set
function isAuthorized(secret) {
  return Boolean(config.shared_secret) && secret === config.shared_secret;
}

// Prefixes text that Google Sheets would interpret as a formula (=, +, -, @) with an apostrophe, so it is stored as plain text
function sheetText(value) {
  return typeof value === 'string' && /^[=+\-@\t\r]/.test(value) ? "'" + value : value;
}

function doGet(e) {
  if (!isAuthorized(e.parameter.secret)) {
    return ContentService.createTextOutput('Unauthorized').setMimeType(ContentService.MimeType.TEXT);
  }

  var action = e.parameter.action;

  // Return all order numbers from multiple sheets as JSON array
  if (action === 'getAllOrderNumbers') {
    var spreadsheet = SpreadsheetApp.getActiveSpreadsheet();
    var sheetNames = ['Trainings', 'Open', 'Deleted'];
    var allOrderNumbers = [];

    for (var i = 0; i < sheetNames.length; i++) {
      var sheet = spreadsheet.getSheetByName(sheetNames[i]);

      if (!sheet) {
        Logger.log('Sheet "' + sheetNames[i] + '" not found - skipping');
        continue;
      }

      var lastRow = sheet.getLastRow();
      if (lastRow < 2) {
        continue; // No data in this sheet
      }

      // Get order numbers from column 7 (G)
      var columnValues = sheet.getRange(2, 7, lastRow - 1).getValues();
      var orderNumbers = columnValues
        .flat()
        .filter(function (val) {
          return val !== '';
        })
        .map(function (val) {
          return val.toString();
        });

      allOrderNumbers = allOrderNumbers.concat(orderNumbers);
    }

    // Remove duplicates
    var uniqueOrderNumbers = allOrderNumbers.filter(function (value, index, self) {
      return self.indexOf(value) === index;
    });

    Logger.log('Found ' + uniqueOrderNumbers.length + ' unique order numbers across all sheets');

    return ContentService.createTextOutput(JSON.stringify(uniqueOrderNumbers)).setMimeType(ContentService.MimeType.JSON);
  }

  return ContentService.createTextOutput('Invalid_Action').setMimeType(ContentService.MimeType.TEXT);
}

function doPost(e) {
  var sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('Trainings');

  Logger.log('Received POST request');

  try {
    var data = JSON.parse(e.postData.contents);

    if (!isAuthorized(data['secret'])) {
      return ContentService.createTextOutput('Unauthorized').setMimeType(ContentService.MimeType.TEXT);
    }

    var insertedDate = data['inserted_date'] || '';
    var productVariationAppointmentDate = data['product_variation_appointment_date'] || '';
    var productVariationAppointmentTime = data['product_variation_appointment_time'] || '';
    var productName = data['product_name'] || '';
    var productQuantity = data['product_quantity'] || '';
    var productVariationOwnPortafilterMachine = data['product_variation_own_portafilter_machine'] || '';
    var orderNumber = data['order_number'] || '';
    var giftCardId = data['gift_card_id'] || '';
    var customerName = data['customer_name'] || '';
    var customerEmail = data['customer_email'] || '';
    var customerPhone = data['customer_phone'] ? "'" + data['customer_phone'] : '';
    var customerOrderNotes = data['customer_order_notes'] || '';

    sheet.appendRow([
      insertedDate,
      productVariationAppointmentDate,
      sheetText(productVariationAppointmentTime),
      sheetText(productName),
      productQuantity,
      sheetText(productVariationOwnPortafilterMachine),
      orderNumber,
      sheetText(giftCardId),
      sheetText(customerName),
      sheetText(customerEmail),
      customerPhone,
      sheetText(customerOrderNotes),
    ]);

    Logger.log('Data appended to sheet');

    return ContentService.createTextOutput('Success').setMimeType(ContentService.MimeType.JSON);
  } catch (error) {
    Logger.log('Error: ' + error.toString());
    return ContentService.createTextOutput('Error: ' + error.toString()).setMimeType(ContentService.MimeType.JSON);
  }
}
