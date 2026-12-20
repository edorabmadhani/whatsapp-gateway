import { myCache } from "../lib/cache.js";
import express from "express";
import path from "path";
import { fileURLToPath } from "url";
const router = express.Router();

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

import * as controllers from "../controllers/index.js";
import { initialize } from "../whatsapp.js";
import { clearChatSession } from "../controllers/incomingMessage.js";
import { checkDestination } from "../lib/middleware.js";

router.get("/", (req, res) => {
  res.sendFile(path.join(__dirname, "../../public/index.html"));
});

router.post("/backend-logout", controllers.deleteCredentials);

router.post("/backend-generate-qr", controllers.createInstance);

router.post("/backend-initialize", initialize);

router.post(
  "/backend-send-list",
  checkDestination,
  controllers.sendListMessage
);

router.post(
  "/backend-send-button",
  checkDestination,
  controllers.sendButtonMessage
);
router.post("/backend-send-media", checkDestination, controllers.sendMedia);

router.post("/backend-send-sticker", checkDestination, controllers.sendSticker);

router.post("/backend-send-text", checkDestination, controllers.sendText);

router.post("/backend-delete-message", checkDestination, controllers.deleteMessage);

router.post("/backend-remove-participant", checkDestination, controllers.removeParticipant);

router.post("/backend-add-participant", checkDestination, controllers.addParticipant);

router.post("/backend-group-invite-code", checkDestination, controllers.getGroupInviteCode);

router.post("/backend-group-invite-revoke", checkDestination, controllers.revokeGroupInviteCode);

// Tanpa checkDestination: tujuannya link undangan, bukan nomor/JID.
// Tetap dijaga secret /backend-* di server.js.
router.post("/backend-group-invite-info", controllers.getGroupInviteInfo);

router.post("/backend-group-metadata", controllers.getGroupMetadata);
router.post("/backend-join-group", controllers.joinGroupByInvite);

router.post("/backend-send-text-channel", controllers.sendTextChannel);

router.post("/backend-send-location", checkDestination, controllers.sendLocation);

router.post("/backend-send-product", checkDestination, controllers.sendProduct);

router.post("/backend-send-vcard", checkDestination, controllers.sendVcard);

router.post("/backend-send-poll", checkDestination, controllers.sendPoll);

router.post("/backend-getgroups", controllers.fetchGroups);

router.post("/backend-getchannel", controllers.fetchChannel);

// MESIN BLAST MPWA DICABUT DI DANWA.
//
// Penjadwalan kampanye dipegang mesin kirim aplikasi (JalankanKampanye +
// KirimSatuPesanJob), yang punya warmup, mode bergiliran, penyebaran fasa, dan
// circuit breaker. Dua penjadwal di atas satu kolam nomor bukan sekadar
// mubazir — itu cara paling cepat membuat nomor kena banned, karena keduanya
// tidak saling tahu jatah harian yang sudah terpakai.
//
// Tabel `campaigns`/`blasts` yang dipakainya juga tidak ikut ke DANWA, jadi
// membiarkan rutenya terpasang berarti menyediakan tombol yang menembak tabel
// yang tidak ada.
router.post("/backend-logout-device", controllers.logoutDevice);

router.post("/backend-check-number", controllers.checkNumber);

router.post("/backend-clearCache", async (req, res) => {
  clearChatSession();
  await controllers.sendAvailable(req, res);
  await myCache.flushAll();
  console.log("Cache cleared");
  return res.json({ status: "success" });
});

export default router;
