const msgerForm = get(".msger-inputarea");
const msgerInput = get(".msger-input");
const msgerChat = get(".msger-chat");

const BOT_MSGS = [
"Hi, how are you?",
"Turn your location on for find people near you",
"I am powered by ChatGPT 4",
"I feel sleepy! :("];


const BOT_IMG =
  "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Ccircle cx='32' cy='32' r='32' fill='%23579ffb'/%3E%3Crect x='18' y='22' width='28' height='22' rx='6' fill='%23fff'/%3E%3Ccircle cx='26' cy='32' r='3' fill='%23579ffb'/%3E%3Ccircle cx='38' cy='32' r='3' fill='%23579ffb'/%3E%3Cpath d='M26 39h12' stroke='%23579ffb' stroke-width='2.5' stroke-linecap='round'/%3E%3C/svg%3E";
const PERSON_IMG =
  "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Ccircle cx='32' cy='32' r='32' fill='%2300c441'/%3E%3Ccircle cx='32' cy='25' r='9' fill='%23fff'/%3E%3Cpath d='M16 50c2-9 9-14 16-14s14 5 16 14' fill='%23fff'/%3E%3C/svg%3E";
const BOT_NAME = "Admin";
const PERSON_NAME = "User";

const initialTime = get(".msg-info-time");
if (initialTime && !initialTime.textContent) {
  initialTime.textContent = formatDate(new Date());
}
const initialImg = get(".left-msg .msg-img");
if (initialImg && !initialImg.style.backgroundImage) {
  initialImg.style.backgroundImage = `url("${BOT_IMG}")`;
}

msgerForm.addEventListener("submit", event => {
  event.preventDefault();

  const msgText = msgerInput.value;
  if (!msgText) return;
  appendMessage(PERSON_NAME, PERSON_IMG, "right", msgText);
  msgerInput.value = "";
  botResponse();
});

function appendMessage(name, img, side, text) {
  const safeSide = side === "right" ? "right" : "left";

  const msg = document.createElement("div");
  msg.className = `msg ${safeSide}-msg`;

  const msgImg = document.createElement("div");
  msgImg.className = "msg-img";
  if (img) {
    msgImg.style.backgroundImage = `url("${String(img).replace(/"/g, '\\"')}")`;
  }

  const msgBubble = document.createElement("div");
  msgBubble.className = "msg-bubble";

  const msgInfo = document.createElement("div");
  msgInfo.className = "msg-info";

  const msgName = document.createElement("div");
  msgName.className = "msg-info-name";
  msgName.textContent = String(name);

  const msgTime = document.createElement("div");
  msgTime.className = "msg-info-time";
  msgTime.textContent = formatDate(new Date());

  const msgText = document.createElement("div");
  msgText.className = "msg-text";
  msgText.textContent = String(text);

  msgInfo.appendChild(msgName);
  msgInfo.appendChild(msgTime);
  msgBubble.appendChild(msgInfo);
  msgBubble.appendChild(msgText);
  msg.appendChild(msgImg);
  msg.appendChild(msgBubble);

  msgerChat.appendChild(msg);
  msgerChat.scrollTop = msgerChat.scrollHeight;
}
function botResponse() {
  const r = random(0, BOT_MSGS.length - 1);
  const msgText = BOT_MSGS[r];
  const delay = msgText.split(" ").length * 100;

  setTimeout(() => {
    appendMessage(BOT_NAME, BOT_IMG, "left", msgText);
  }, delay);
}
// Utils
function get(selector, root = document) {
  return root.querySelector(selector);
}
function formatDate(date) {
  const h = "0" + date.getHours();
  const m = "0" + date.getMinutes();

  return `${h.slice(-2)}:${m.slice(-2)}`;
}
function random(min, max) {
  return Math.floor(Math.random() * (max - min + 1) + min);
}