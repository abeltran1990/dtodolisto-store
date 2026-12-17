// v1.1

// This is the basic definition of routing config at the front end
var rtr_base = '',
    rtr_at = '',
    rtr_rt = '',
    rtr_token_duration = null,
    rtr_token_exp = null;

var rtr_url = '';
    rtr_url = rtr_url.replace(/^\/+/, '');
    rtr_url = rtr_base + rtr_url;

var rtr_curr_time = Math.floor(new Date().getTime() / 1000),
    rtr_exp_time = 0,
    rtr_exp_threshold = 30, // number of seconds left for token expiration for the warning to show
    rtr_exp_warning = null,
    rtr_exp_warning_showed = false,
    rtr_exp_warning_time = 0,
    rtr_exp_timer = 0,
    rtr_exp_countdown = 0,
    rtr_act_threshold = 30, // Seconds of inactivity for the rtr_act_active flag to be set to false
    rtr_act_exp = 0, // Expiration datetime for inactivity to be marked
    rtr_act_active = true,
    rtr_act_timer = 0;

function rtrSaveBackendData( baseURL, page, accessToken, refreshToken, tokenDuration, tokenExp ) {
    rtr_base = baseURL;
    rtr_url = page;
    rtr_url = rtr_url.replace(/^\/+/, '');
    rtr_url = rtr_base + rtr_url;

    if (!baseURL || !page) {
        console.log("BaseURL and page are not set correctly!");
    }

    rtr_at = accessToken;
    rtr_rt = refreshToken;
    rtr_token_duration = tokenDuration;
    rtr_token_exp = tokenExp;

    rtrResetSessionWarning();

    if (!rtr_at || !rtr_rt || !rtr_token_duration || !rtr_token_exp) {
        console.log("Token data is not set!");
    }
}    

function rtrSetExpTokenThresholds( warningThreshold, activityThreshold ) {
    rtr_exp_threshold = warningThreshold;
    rtr_act_threshold = activityThreshold;
    rtrResetSessionWarning();
}

async function callAPI(url, method, params, callback){

    var myHeaders = new Headers();
        myHeaders.append("Content-Type", "application/json");
        myHeaders.append("Authorization", "Bearer "+rtr_at);
        myHeaders.append("Authorization-Refresh", rtr_rt);

    var raw_params = JSON.stringify(params);

    var requestOptions = {
        method: method,
        headers: myHeaders,
        redirect: 'follow'
    };
    if (method == 'POST') {
        requestOptions.body = raw_params;
    }

    await fetch(url, requestOptions)
        .then(response => response.json())
        .then(result => { 
            callback(result);
        })
        .catch(error => console.log('error', error));

}

function rtrLoadScript(url) {
    return new Promise((resolve, reject) => {
      try {
        const script = document.createElement("script");
        script.src = url;
  
        script.onload = function () {
          resolve(true);
        };
  
        script.onerror = function () {
          reject(new Error(`Failed to load script: ${url}`));
        };
  
        // Append and execute the script
        document.documentElement.firstChild.appendChild(script);
      } catch (error) {
        reject(error);
      }
    });
};

function rtrLoadCSS(url) {
    return new Promise((resolve, reject) => {
      try {
        const link = document.createElement("link");
        link.rel = "stylesheet";
        link.href = url;
  
        link.onload = function () {
          resolve(true);
        };
  
        link.onerror = function () {
          reject(new Error(`Failed to load stylesheet: ${url}`));
        };
  
        // Append and load the CSS file
        document.head.appendChild(link);
      } catch (error) {
        reject(error);
      }
    });
};

function setupGA(gtagID) {

    const gtagExists = typeof window.gtag === 'function' ? true : false;
    const gtagIDExists = gtagID === '' ? false : true;
    if (gtagIDExists) {
        if (gtagExists) {
                gtag('config', gtag);
        } else {

            var script1 = document.createElement('script');
            script1.src = `https://www.googletagmanager.com/gtag/js?id=${gtagID}`;
            script1.async = true;
            document.getElementsByTagName('head')[0].appendChild(script1);

            var script2 = document.createElement("script");
            script2.type = "text/javascript";
            script2.innerHTML = `
                window.dataLayer = window.dataLayer || []; 
                function gtag(){dataLayer.push(arguments);} 
                gtag('js', new Date()); 
                gtag('config', '${gtagID}');
            `;
            document.getElementsByTagName('head')[0].appendChild(script2);
        }
    }

}

function sendGAEvent( event_name ) {
    if (event_name) {
        try {
            gtag('event', event_name );
        } catch (e) {
            console.log('GA is not available.');
        }
    }
}

document.addEventListener("DOMContentLoaded", function() { 

    // rtrResetSessionWarning();

    document.addEventListener("scroll", function() { rtrResetActivityCountdown(); });
    document.addEventListener("click", function() { rtrResetActivityCountdown(); });
    document.addEventListener("mousemove", function() { rtrResetActivityCountdown(); });
    document.addEventListener("touchmove", function() { rtrResetActivityCountdown(); });
    document.addEventListener("keydown", function() { rtrResetActivityCountdown(); });

});

function rtrResetActivityCountdown() {

    clearTimeout(rtr_act_timer);
    rtr_act_active = true;
    rtr_act_time = rtr_act_threshold;
    let tmp_curr_time = new Date();
    rtr_act_exp = tmp_curr_time;
    tmp_curr_time = Math.floor( tmp_curr_time.getTime() / 1000);
    rtr_act_exp.setSeconds(rtr_act_exp.getSeconds() + rtr_act_threshold);
    rtr_act_exp = Math.floor( rtr_act_exp.getTime() / 1000);

    rtr_act_timer = setTimeout(function() {
        rtr_act_active = false;
    }, rtr_act_threshold*1000);

}

function rtrResetSessionWarning() {

    rtr_curr_time = Math.floor(new Date().getTime() / 1000);
    if (rtr_token_exp != null) {
        rtr_exp_time = rtr_token_exp - rtr_curr_time;
        rtr_exp_warning_time = (rtr_exp_time < rtr_exp_threshold) ? 10 : (rtr_exp_time - rtr_exp_threshold) * 1000;
        rtr_exp_warning = null;
        rtr_exp_warning_showed = false;

        rtr_exp_warning = document.getElementById('rtr-exp-warning');
        if (rtr_exp_warning !== null) { rtr_exp_warning.remove(); }

        clearTimeout(rtr_exp_timer);
        rtr_exp_timer = setTimeout(function() {

            if (rtr_act_active) {
                rtrSessionKeepAlive();
            } else {

                if (!rtr_exp_warning_showed) {
                    rtrCreateSessionWarning();
                    rtr_exp_warning_showed = true;
                }

                let rtr_exp_secs = document.getElementById('rtr-exp-countdown-secs'),
                    rtr_expcircle = document.getElementById('rtr-exp-countdown-circle');

                clearInterval(rtr_exp_countdown);
                rtr_exp_countdown = setInterval(function() {
                    let rtr_curr_time = Math.floor(new Date().getTime() / 1000),
                    rtr_exp_time = rtr_token_exp - rtr_curr_time;

                    if (rtr_exp_time < 0) {
                        clearTimeout(rtr_exp_timer);
                        clearInterval(rtr_exp_countdown);
                        rtrExpireToken();
                    } else {
                        rtr_exp_secs.innerHTML = rtr_exp_time;
                        rtr_expcircle.style.strokeDashoffset = Math.floor( rtr_exp_time*(126/rtr_exp_threshold));
                    }

                }, 1000);

            }

        }, rtr_exp_warning_time);

    }

}

function rtrCreateSessionWarning() {

    var body = document.body,
        rtrWarning = document.createElement('div'),
        rtrWarningSession = document.createElement('div'),
        rtrWarningTopText = document.createElement('p')
        rtrWarningBotText = document.createElement('p')
        rtrWarningTimer = document.createElement('div'),
        rtrWarningTimerTime = document.createElement('label'),
        rtrWarningTimerCountdown = document.createElementNS('http://www.w3.org/2000/svg', 'svg'),
        rtrWarningTimerG = document.createElementNS('http://www.w3.org/2000/svg', 'g'),
        rtrWarningTimerCircle = document.createElementNS('http://www.w3.org/2000/svg', 'circle'),
        rtrWarningTimerLabel = document.createElement('label'),

        rtrWarningButtons = document.createElement('div'),
        rtrWarningKeep = document.createElement('button'),
        rtrWarningClose = document.createElement('button');


    rtrWarningTopText.innerHTML = "Your session will expire in";
    rtrWarningTopText.classList.add('normal-text');
    rtrWarningTimerTime.id = 'rtr-exp-countdown-secs';
    rtrWarningTimerTime.innerHTML = "0";
    rtrWarningTimerTime.classList.add('seconds-time');
    rtrWarningTimer.append(rtrWarningTimerTime);

    rtrWarningTimerCircle.id = 'rtr-exp-countdown-circle';
    rtrWarningTimerCircle.classList.add('circle-animation');
    rtrWarningTimerG.append(rtrWarningTimerCircle);
    rtrWarningTimerCountdown.append(rtrWarningTimerG);
    rtrWarningTimer.append(rtrWarningTimerCountdown);
    rtrWarningTimerLabel.innerHTML = "sec";
    rtrWarningTimerLabel.classList.add('seconds-label');
    rtrWarningTimer.append(rtrWarningTimerLabel);
    rtrWarningTimer.classList.add('rtr-exp-warning-timer');

    rtrWarningBotText.innerHTML = "Click below to keep the session alive.";
    rtrWarningBotText.classList.add('small-text');

    rtrWarningKeep.innerHTML = "Keep alive";
    rtrWarningKeep.classList.add('primary-button');
    rtrWarningButtons.append(rtrWarningKeep);
    rtrWarningClose.innerHTML = "Close session";
    rtrWarningClose.classList.add('secondary-button');
    rtrWarningButtons.append(rtrWarningClose);

    rtrWarningSession.append(rtrWarningTopText);
    rtrWarningSession.append(rtrWarningTimer);
    rtrWarningSession.append(rtrWarningBotText);
    rtrWarningButtons.classList.add('rtr-exp-warning-buttons');
    rtrWarningSession.append(rtrWarningButtons);
    rtrWarningSession.classList.add('rtr-exp-closing-session');
    rtrWarning.append(rtrWarningSession);
    rtrWarning.id = 'rtr-exp-warning';
    body.append(rtrWarning);

    rtrWarningKeep.addEventListener('click', rtrSessionKeepAlive );
    rtrWarningClose.addEventListener('click', rtrExpireToken );

}

function rtrSessionKeepAlive() {
    clearInterval(rtr_exp_countdown);
    clearTimeout(rtr_exp_timer);
    rtr_exp_timer = null;
    rtrRefreshToken(rtrResetSessionWarning);
}

async function rtrRefreshToken(callback){

    var api_url = rtr_base+"token-refresh";

    callAPI(api_url, 'POST', null, result => {
        if (result.success) {
            if (result.access_token) {
                rtr_at = result.access_token;
            }
            if (result.refresh_token) {
                rtr_rt = result.refresh_token;
            }
            if (result.expiration) {
                rtr_token_exp = result.expiration;
            }
            if (typeof callback === "function") {
                callback();
            }
        } else {
            console.log(result.msg);
        }
        rtr_exp_warning = false;
    });

}

function rtrExpireToken() {
    
    clearInterval(rtr_exp_countdown);
    clearTimeout(rtr_exp_timer);
    clearTimeout(rtr_act_timer);

    var body = document.body,
        rtrExpired = document.createElement('div'),
        rtrExpiredClose = document.createElement('div'),
        rtrExpiredCenterDiv = document.createElement('div'),
        rtrExpiredButton = document.createElement('button'),
        rtrExpiredText = document.createElement('span'),
        rtrExpiredLogo = document.createElement('img');


    rtrExpiredLogo.src = "logo.jpg";
    rtrExpiredLogo.alt = document.title;
    rtrExpiredLogo.classList.add('rtr-expired-logo');
    rtrExpiredText.innerHTML = "The session has expired!<br/>Press the button or refresh the page to login again.";
    rtrExpiredCenterDiv.append(rtrExpiredText);
    rtrExpiredCenterDiv.classList.add('center');
    rtrExpired.append(rtrExpiredLogo);
    rtrExpired.append(rtrExpiredCenterDiv);
    rtrExpiredButton.innerHTML = "Log In";
    rtrExpired.append(rtrExpiredButton);
    rtrExpired.id = 'rtr-expired';
    rtrExpired.classList.add('rtr-expired');
    body.innerHTML = "";
    body.classList.add('rtr-token-expired');
    body.append(rtrExpired);

    document.cookie = "authorization=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/;";
    document.cookie = "authorization-refresh=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/;";

    rtrExpiredButton.addEventListener('click', function(event) {
        window.location.reload(true);
    });

}

// Not sure if this is used or is temporary stuff
function createBanner(config, location) {
  var body = document.body,
      rtrBanner = document.createElement('div'),
      rtrBannerClose = document.createElement('div'),
      rtrBannerLink = document.createElement('a'),
      rtrBannerCenterDiv = document.createElement('div'),
      rtrBannerText = document.createElement('span');

  var rtrBannerTarget = "_blank";

  rtrBannerText.innerHTML = config.text;
  rtrBannerCenterDiv.append(rtrBannerText);
  rtrBannerCenterDiv.classList.add('center');
  rtrBannerLink.append(rtrBannerCenterDiv);
  rtrBannerLink.href = config.bannerURL;
  rtrBannerLink.target = rtrBannerTarget;
  rtrBannerLink.style.color = config.selectedTextColor;
  rtrBannerClose.classList.add('rtr-banner-close', 'material-symbols-outlined');
  rtrBannerClose.innerHTML = "close";
  rtrBanner.append(rtrBannerClose);
  rtrBanner.append(rtrBannerLink);
  rtrBanner.id = 'rtr-banner';
  rtrBanner.classList.add('rtr-banner');
  rtrBanner.style.height = config.bannerHeight;
  rtrBanner.style.fontSize = config.fontSize;
  rtrBanner.style.backgroundColor = config.selectedBackgroundColor;

  if (!location) {
      body.insertBefore(rtrBanner, body.firstChild);
  } else {          
      location.insertBefore(rtrBanner, location.firstChild);
  }
  
  rtrBannerClose.addEventListener('click', function(event) {
      rtrBanner.remove();
      // rtrBanner.style.display = "none";
  });

};