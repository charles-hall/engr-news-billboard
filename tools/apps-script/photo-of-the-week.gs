/**
 * Photo of the Week feed for the billboard slides.
 *
 * Reads one Google Drive folder and returns its newest photo as JSON, image
 * included, for api/photo-week.php on the billboard server. The script runs as
 * the person who deploys it, so the folder stays private: nobody needs a
 * public link, a Google Cloud project or an API key.
 *
 * Setup (once):
 *   1. Create the Drive folder and copy its ID from the URL
 *      (drive.google.com/drive/folders/THIS_PART).
 *   2. script.google.com > New project. Paste this file into Code.gs.
 *   3. Project Settings > Script properties > add:
 *        FOLDER_ID = the folder ID
 *        TOKEN     = any long random string (the billboard server sends it)
 *   4. Project Settings > tick "Show appsscript.json", then replace that file
 *      with the manifest in appsscript.json next to this file.
 *   5. Deploy > New deployment > Web app.
 *        Execute as: Me
 *        Who has access: Anyone
 *      Authorize when asked, then copy the Web app URL.
 *   6. Put the Web app URL and TOKEN in config.local.php on the server.
 *
 * Each week: drop a photo into the folder. In Drive, open the file's details
 * and fill in its Description:
 *   first line            -> caption shown on the slide
 *   a line "Photo: Name"  -> photo credit (or end the caption with
 *                            "Photo by Name")
 * With no description, the file name (minus the extension) is the caption.
 */

var MAX_EDGE = 2400; // long edge of the image sent to the slide, in pixels

function doGet(e) {
  var props = PropertiesService.getScriptProperties();
  var token = props.getProperty('TOKEN');
  var folderId = props.getProperty('FOLDER_ID');

  if (!token || !folderId) {
    return json_({ error: 'Script properties FOLDER_ID and TOKEN are not set.' });
  }
  if (!e || !e.parameter || e.parameter.token !== token) {
    return json_({ error: 'Not authorized.' });
  }

  var newest = null;
  var files = DriveApp.getFolderById(folderId).getFiles();
  while (files.hasNext()) {
    var f = files.next();
    if (f.isTrashed() || String(f.getMimeType()).indexOf('image/') !== 0) {
      continue;
    }
    if (!newest || f.getDateCreated() > newest.getDateCreated()) {
      newest = f;
    }
  }

  if (!newest) {
    return json_({ error: 'The folder has no photos yet.' });
  }

  var text = parseDescription_(newest.getDescription(), newest.getName());
  var image = resizedJpeg_(newest);

  return json_({
    id: newest.getId(),
    name: newest.getName(),
    caption: text.caption,
    credit: text.credit,
    addedISO: newest.getDateCreated().toISOString(),
    updatedISO: newest.getLastUpdated().toISOString(),
    mimeType: 'image/jpeg',
    imageBase64: image ? Utilities.base64Encode(image) : null
  });
}

/** Caption is the first line that is not the credit; credit is "Photo: Name". */
function parseDescription_(description, fileName) {
  var caption = '';
  var credit = '';
  String(description || '').split(/\r?\n/).forEach(function (line) {
    var l = line.trim();
    if (!l) { return; }
    var m = /^(photo|photo by|photographer|credit)\s*[:\-]\s*(.+)$/i.exec(l);
    if (m) {
      if (!credit) { credit = m[2].trim(); }
    } else if (!caption) {
      caption = l;
    }
  });
  // Credit written at the end of the caption line: "... feature. Photo by
  // Adam Jennings" or "... (Photo: Adam Jennings)".
  if (!credit && caption) {
    var inline = /^(.*?)[\s,;]*\(?\s*(?:photo by|photo:|photo credit:|credit:)\s*([^()]+?)\s*\)?\.?\s*$/i.exec(caption);
    if (inline && inline[2]) {
      credit = inline[2].trim();
      caption = inline[1].trim();
    }
  }
  if (!caption) {
    caption = String(fileName || '').replace(/\.[a-z0-9]{2,5}$/i, '').replace(/[_-]+/g, ' ').trim();
  }
  return { caption: caption, credit: credit };
}

/**
 * The photo as a JPEG no larger than MAX_EDGE on its long side.
 *
 * Drive's thumbnail service resizes on request, which keeps a 30 MB camera
 * original from being sent to the billboard. Falls back to the original bytes
 * if the thumbnail is not ready yet (just after an upload).
 */
function resizedJpeg_(file) {
  var auth = { Authorization: 'Bearer ' + ScriptApp.getOAuthToken() };
  try {
    var meta = UrlFetchApp.fetch(
      'https://www.googleapis.com/drive/v3/files/' + file.getId() + '?fields=thumbnailLink&supportsAllDrives=true',
      { headers: auth, muteHttpExceptions: true }
    );
    var link = JSON.parse(meta.getContentText()).thumbnailLink;
    if (link) {
      var sized = link.replace(/=s\d+$/, '') + '=s' + MAX_EDGE;
      var res = UrlFetchApp.fetch(sized, { headers: auth, muteHttpExceptions: true });
      if (res.getResponseCode() === 200) {
        return res.getBlob().getBytes();
      }
    }
  } catch (err) {
    // fall through to the original
  }
  return file.getBlob().getBytes();
}

function json_(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj))
    .setMimeType(ContentService.MimeType.JSON);
}
