<?php

/**
 * What the Mentora Brain chatbot knows (the chat widget on the home page, api/v1/chat.php).
 *
 * 1. Fill in the company facts below. Empty facts are never guessed: the bot says it doesn't have that
 *    information yet and points to hello@mentora.ph.
 * 2. Each topic has an answer and example questions. The brain learns from the questions which topic a
 *    visitor means, so add the ways people actually ask (English, Taglish, short or long). Small typos
 *    are corrected automatically, so you don't need to add misspellings.
 * 3. Answers are chat replies: write them the way a friendly support person would say them, in full
 *    sentences that make sense on their own (the topic title isn't shown in the chat). Keep each message short:
 *    a blank line ("\n\n") starts a new chat bubble, and lines starting with "1. " or "- " show as a list.
 * 4. After editing, retrain: "Train now" on Admin → Screening → Mentora Brain, or
 *    php ai/shell.php -c "train chat". (The chatbot also retrains itself in memory when this file is newer.)
 *
 * Everything here is public: anyone visiting the site can read these answers. Never put private details here.
 */

declare(strict_types=1);

return [
    'company' => [
        'name' => 'Mentora PH',
        'full_name' => 'Mentora Philippines',
        'email' => 'hello@mentora.ph',
        // Fill these in. Leave '' until you have the real, approved wording.
        'ceo' => '',            // e.g. 'Mentora PH is led by Juan dela Cruz, our founder and CEO.'
        'founded' => '',        // e.g. 'Mentora PH was founded in 2021 in Manila.'
        'history' => '',        // a few sentences on how Mentora started and grew
        'team' => '',           // the leadership / people the public may know about, e.g. 'Our HR lead is …'
        'office' => '',         // the office address, if Mentora has one the public may visit
    ],

    // topic id => title (shown to HR), ask (how a visitor would ask it: used for "Did you mean…?" buttons),
    // answer, example questions, optional link ['label', 'href' from the site root],
    // optional 'fact' (a company fact above that IS the answer: when it's empty, the bot says it doesn't know yet),
    // optional 'adds' (a company fact added to the answer when it's filled in).
    'topics' => [
        'greeting' => [
            'title' => 'Greeting',
            'ask' => 'Hi!',
            'answer' => "Hi there! I'm Mentora's virtual assistant. What would you like to know? I can help with applying, the Employee VA and internship pathways, training, and how things work at Mentora.",
            'questions' => ['hi', 'hello', 'hey', 'hey there', 'good morning', 'good afternoon', 'good evening', 'good day', 'kumusta', 'hello po', 'hi po', 'hi mentora', 'yo', 'hello anyone there', 'is anyone there', 'magandang umaga', 'magandang hapon'],
        ],
        'thanks' => [
            'title' => 'Thanks',
            'ask' => 'Thank you!',
            'answer' => "You're welcome! Is there anything else I can help you with?",
            'questions' => ['thanks', 'thank you', 'salamat', 'salamat po', 'thank you po', 'ty', 'thanks a lot', 'thank you so much', 'that helps', 'that helped', 'very helpful', 'thanks for the info'],
        ],
        'goodbye' => [
            'title' => 'Goodbye',
            'ask' => 'Bye!',
            'answer' => 'Thanks for stopping by! Good luck, and feel free to come back anytime you have questions.',
            'questions' => ['bye', 'goodbye', 'bye bye', 'see you', 'see you later', 'thats all', 'that is all', 'nothing else', 'no more questions', 'im done', 'ingat'],
        ],
        'ok' => [
            'title' => 'Okay',
            'ask' => 'Okay',
            'answer' => 'Got it! Let me know if there’s anything else you’d like to know about Mentora.',
            'questions' => ['ok', 'okay', 'ok ok', 'hm', 'i see', 'got it', 'noted', 'nice', 'cool', 'great', 'alright', 'sige', 'haha', 'wow', 'oh', 'yes', 'no', 'sure', 'understood'],
        ],
        'bot' => [
            'title' => 'About the chatbot',
            'ask' => 'Are you a bot?',
            'answer' => "I'm a chatbot, not a person: Mentora's virtual assistant, built by Mentora and running on Mentora's own system.\n\nI answer from Mentora's official information, and if I don't know something, I'll tell you.\n\nTo talk with someone from the team, email hello@mentora.ph.",
            'questions' => ['who are you', 'what are you', 'are you a bot', 'are you a robot', 'is this a bot', 'am i talking to a bot', 'am i talking to a robot', 'bot', 'robot', 'chat bot', 'are you human', 'are you a real person', 'are you real', 'is this a real person', 'are you ai', 'are you an ai', 'is this ai', 'is this an ai chatbot', 'ai ba to', 'is this automated', 'are you chatgpt', 'what is mentora brain', 'who made you', 'who created you', 'who built you', 'who am i talking to', 'tao ka ba', 'bot ka ba', 'what is your name', 'your name', 'do you have a name'],
        ],
        'human' => [
            'title' => 'Talk to a person',
            'ask' => 'Can I talk to a person?',
            'answer' => "Of course. I'm a chatbot, so to reach a real person, email the Mentora team at hello@mentora.ph.\n\nInclude your name and your question, and the team will help you from there.",
            'questions' => ['can i talk to a person', 'talk to a human', 'talk to a real person', 'speak to someone', 'speak to a human', 'i want to talk to someone', 'connect me to a person', 'live agent', 'live chat', 'real person please', 'human please', 'can someone help me', 'pwede makausap ng tao'],
        ],
        'about' => [
            'title' => 'About Mentora',
            'ask' => 'What is Mentora?',
            'answer' => "Mentora PH (Mentora Philippines) trains and places virtual assistants (VAs).\n\nWe work with two groups:\n- Employee VAs, for full-time roles\n- Student interns, who need school-accredited work experience\n\nRecruitment, onboarding, training and development all happen in one workspace, so applicants, mentors and people teams can focus on progress.",
            'questions' => ['mentora', 'what is mentora', 'tell me about mentora', 'about mentora', 'about the company', 'tell me about the company', 'what kind of company is mentora', 'what is the company name', 'company name', 'what company is this', 'what does mentora do', 'what do you do', 'mentora ph', 'mentora philippines', 'what is this website', 'what is this site', 'is mentora legit', 'is this legit', 'ano ang mentora'],
            'link' => ['About us', 'about.php'],
        ],
        'mission' => [
            'title' => 'Mission and vision',
            'ask' => 'What is your mission?',
            'answer' => "Our mission is to make every first step count: we give every applicant a clear, supported path into meaningful work, with the training, mentoring and feedback they need to grow with confidence.\n\nOur vision is a workplace where people grow together, a connected community where interns, employees, mentors and people teams learn from each other and every contribution is seen.",
            'questions' => ['what is your mission', 'mission', 'vision', 'mission and vision', 'what are your values', 'values', 'goal of mentora', 'why does mentora exist', 'purpose', 'what do you believe in'],
            'link' => ['About us', 'about.php'],
        ],
        'history' => [
            'title' => 'History',
            'ask' => 'How did Mentora start?',
            'fact' => 'history',
            'answer' => '',
            'questions' => ['history', 'history of mentora', 'how did mentora start', 'when was mentora founded', 'when did mentora start', 'founded', 'how old is mentora', 'how long has mentora been around', 'background of the company', 'story of mentora', 'kailan nagsimula'],
            'link' => ['Our story', 'about.php#story'],
        ],
        'ceo' => [
            'title' => 'Leadership',
            'ask' => 'Who is the CEO?',
            'fact' => 'ceo',
            'answer' => '',
            'questions' => ['who is the ceo', 'ceo', 'who is the founder', 'founder', 'who owns mentora', 'owner', 'who runs mentora', 'president', 'boss', 'head of mentora', 'who is in charge', 'sino ang ceo', 'sino may ari'],
        ],
        'people' => [
            'title' => 'The people at Mentora',
            'ask' => 'Who works at Mentora?',
            'adds' => 'team',
            'answer' => "Mentora is a community of:\n- Employee VAs and interns\n- agents, who mentor each team\n- an HR / people team, who review applications\n\nEach department has one agent who supervises its team.",
            'questions' => ['who works at mentora', 'people', 'team', 'who are the people', 'staff', 'employees of mentora', 'who are the mentors', 'who is hr', 'members', 'community', 'how big is the team'],
            'link' => ['About us', 'about.php'],
        ],
        'location' => [
            'title' => 'Location',
            'ask' => 'Where are you located?',
            'adds' => 'office',
            'adds_missing' => "I don't have an office address to share yet. If you need one, email hello@mentora.ph.",
            'answer' => 'Mentora is a remote-first team, so most of the work, from training to client support, happens online in your Mentora workspace.',
            'questions' => ['where are you located', 'where is your office', 'location', 'address', 'office address', 'is it work from home', 'work from home', 'wfh', 'remote', 'is this remote', 'onsite', 'on site', 'do i need to report to an office', 'saan kayo', 'saan office'],
        ],
        'hiring' => [
            'title' => 'Hiring',
            'ask' => 'Are you hiring?',
            'answer' => "You can apply any time on this site. Mentora recruits:\n- Employee VAs, for full-time roles\n- Student interns, who need school-accredited work experience\n\nPress Apply to start, or use the recruitment link an agent sent you.",
            'questions' => ['are you hiring', 'hiring', 'hiring ba kayo', 'any job openings', 'job opening', 'vacancy', 'is there a vacancy', 'do you have jobs', 'looking for a job', 'i need a job', 'i am interested', 'im interested', 'interested', 'can i work here', 'can i work with you', 'how can i join', 'naghahanap ako ng trabaho'],
            'link' => ['Apply now', 'auth/signup.php'],
        ],
        'salary' => [
            'title' => 'Pay and benefits',
            'ask' => 'How much is the pay?',
            'answer' => "Pay and benefits aren't posted here, because they depend on the role.\n\nFor Employee VAs, they're discussed with you at the interview & offer step.\n\nIf you're applying as an intern, or have a specific question, email hello@mentora.ph.",
            'questions' => ['how much is the salary', 'salary', 'how much is the pay', 'pay', 'is it paid', 'is the internship paid', 'do interns get paid', 'allowance', 'is there an allowance', 'benefits', 'compensation', 'rate', 'hourly rate', 'how much will i earn', 'magkano sahod', 'magkano sweldo', 'may sahod ba'],
        ],
        'pathways' => [
            'title' => 'Which pathway to choose',
            'ask' => 'Which pathway should I choose?',
            'answer' => "There are two ways in:\n- Employee VA: if you're ready to bring relevant skills to a full-time role\n- Internship: if you're a student who needs supervised, school-accredited work experience",
            'questions' => ['which pathway', 'pathways', 'employee or intern', 'difference between employee va and intern', 'what should i choose', 'what are the options', 'pathway', 'can i apply as intern or employee', 'which one is for me'],
            'link' => ['See the pathways', 'index.php#pathways'],
        ],
        'employee_requirements' => [
            'title' => 'Employee VA requirements',
            'ask' => 'What do I need to be an Employee VA?',
            'answer' => "For the Employee VA role, it helps to have:\n- administrative or client support skills\n- availability for 40 hours a week\n- comfort working in English\n\nHave your updated résumé ready, along with your experience, skills and availability.",
            'questions' => ['employee va requirements', 'requirements for va', 'what do i need to be a va', 'va qualifications', 'virtual assistant requirements', 'full time va', 'requirements employee', 'what skills do i need', 'can i apply without experience', 'no experience', 'do i need experience', 'what are the requirements'],
        ],
        'intern_requirements' => [
            'title' => 'Internship requirements',
            'ask' => 'Internship requirements',
            'answer' => "To apply as an intern, you should:\n- be enrolled in a college or university\n- meet your school's internship requirements\n- be able to commit at least 20 hours a week\n\nKeep your school details, required hours and placement dates ready.",
            'questions' => ['internship requirements', 'intern requirements', 'ojt requirements', 'can students apply', 'what do interns need', 'requirements for ojt', 'school requirements', 'internship qualifications', 'i am a student', 'im a student can i apply'],
        ],
        'apply' => [
            'title' => 'How to apply',
            'ask' => 'How do I apply?',
            'answer' => "Applying takes a few minutes. Here's how:\n\n1. Press Apply on this site, or open the recruitment link an agent sent you.\n2. Sign in or create an account (username and password, or Google).\n3. Choose Employee VA or Internship.\n4. Fill in the form. Employee VAs can also upload a résumé (PDF, DOCX, DOC or TXT) or share a portfolio link.\n\nYou can save your application and finish it later.",
            'questions' => ['how to apply', 'how do i apply', 'apply', 'how do i apply as an intern', 'how to apply for internship', 'how to apply as employee va', 'apply as va', 'where can i submit my resume', 'send my resume', 'application process', 'where do i apply', 'sign up', 'register', 'create an account', 'paano mag apply', 'recruitment link', 'i want to apply'],
            'link' => ['Apply now', 'auth/signup.php'],
        ],
        'va_journey' => [
            'title' => 'How it works as an Employee VA',
            'ask' => 'How does it work as a VA trainee?',
            'answer' => "Here's how it works as an Employee VA, step by step:\n\n1. Application: you send your form or résumé.\n2. Screening: Mentora reviews your skills against what each department needs, and HR decides.\n3. Evaluation.\n4. Interview & offer.\n5. Training: guided modules in your workspace.\n6. Department: you join your team and its agent.\n\nYour workspace always shows which step you're on.",
            'questions' => ['how does it work as a va', 'va trainee process', 'what happens after i apply', 'employee va steps', 'how does mentora work', 'what is the process for va', 'va trainee', 'how it works', 'steps as employee', 'what are the steps', 'after application what next', 'what is next after applying'],
        ],
        'intern_journey' => [
            'title' => 'How it works as an intern',
            'ask' => 'How does the internship work?',
            'answer' => "Here's how the internship works, step by step:\n\n1. Application: you fill in the internship form.\n2. Core training: you start right away, supervised by the agent who sent your link.\n3. Assessment: after the last module, your progress is assessed.\n4. Evaluation by your agent.\n5. Team assignment.\n6. Task reporting: you report your work to your team.",
            'questions' => ['how does the internship work', 'internship', 'internship program', 'the internship', 'va students internship program', 'intern process', 'intern steps', 'what happens as an intern', 'ojt process', 'intern trainee', 'how does it work for interns', 'internship flow', 'do you accept ojt', 'do you have an internship', 'may internship ba kayo', 'tumatanggap ba kayo ng ojt'],
        ],
        'training' => [
            'title' => 'Training',
            'ask' => 'What training will I get?',
            'answer' => "Training happens in your workspace as a set of guided modules, and your progress and hours are tracked.\n\nEmployee VA modules:\n1. Welcome & Company Policies\n2. Optimizing Your Accounts\n3. LinkedIn Profile Optimization\n4. Executive VA Workflow\n5. Client Communication Standards\n6. Information Security & Privacy\n7. Operations Handoff Simulation\n\nIntern modules:\n1. Welcome to Mentora PH\n2. Remote Work Essentials\n3. Optimizing Your Accounts\n4. LinkedIn Profile Optimization\n5. Google Workspace & File Standards\n6. Client Communication Basics\n7. Data Privacy Essentials\n8. Client Support Simulation",
            'questions' => ['training', 'what training', 'modules', 'what will i learn', 'training modules', 'courses', 'lessons', 'is there training', 'is training free', 'how long is training', 'quiz', 'will you train me'],
        ],
        'screening' => [
            'title' => 'How applications are reviewed',
            'ask' => 'How are applications reviewed?',
            'answer' => "Every Employee VA application gets an automatic first review. Mentora looks at:\n- your skills, compared with what each department needs\n- your experience and education\n- how complete your application is\n\nThen a person from HR makes the decision, never the system alone. Only job-relevant qualifications count.\n\nYou can follow your application's status in your workspace.",
            'questions' => ['how are applications reviewed', 'screening', 'ai screening', 'how do you choose', 'will i be accepted', 'how long before i hear back', 'application status', 'status of my application', 'is my application reviewed by ai', 'resume review', 'how do you decide', 'when will i know', 'did i pass', 'when will i know if i passed', 'was i accepted'],
        ],
        'mentors' => [
            'title' => 'Mentors and agents',
            'ask' => 'Will I have a mentor?',
            'answer' => "Yes. Every team has an agent who guides it. Your agent:\n- tracks your training\n- writes your evaluations\n- gives you feedback\n\nInterns are supervised by the agent who sent their recruitment link.",
            'questions' => ['mentor', 'mentors', 'who will guide me', 'agent', 'supervisor', 'who is my agent', 'will i have a mentor', 'coach', 'who will train me'],
        ],
        'hours' => [
            'title' => 'Hours and schedule',
            'ask' => 'What are the working hours?',
            'answer' => "Mentora works on an open shift: no fixed hours and no late check-ins, so you can work at any time.\n\nYour hours are tracked automatically while you're active in your workspace.\n\nHours per week:\n- Employee VAs: 40 hours\n- Interns: at least 20 hours, until your school's required hours are done",
            'questions' => ['hours', 'schedule', 'working hours', 'shift', 'how many hours', 'is it flexible', 'night shift', 'day shift', 'time in', 'attendance', 'part time', 'can i work part time', 'weekends'],
        ],
        'evaluation' => [
            'title' => 'Evaluations',
            'ask' => 'How am I evaluated?',
            'answer' => "Your agent evaluates you with clear, fair reviews, for example:\n- an initial assessment\n- a midpoint evaluation\n- a final evaluation\n\nEach one appears in your workspace once it's published.",
            'questions' => ['evaluation', 'evaluations', 'how am i evaluated', 'when is my evaluation', 'performance review', 'performance evaluation', 'assessment', 'grades', 'feedback', 'final evaluation'],
        ],
        'workspace' => [
            'title' => 'Your workspace',
            'ask' => 'What is the workspace?',
            'answer' => "Once you sign in, your workspace shows:\n- your application, and which step you're on\n- training and evaluations\n- reports and documents\n- messages and notifications\n\nYou can save your application and come back to it later.",
            'questions' => ['workspace', 'dashboard', 'account', 'my account', 'can i save my application', 'continue later', 'sign in', 'log in', 'login', 'my profile', 'portal'],
            'link' => ['Sign in', 'auth/signin.php'],
        ],
        'account_help' => [
            'title' => 'Sign-in problems',
            'ask' => 'I can’t sign in',
            'answer' => "Sorry about that! Check that you're using the same sign-in you signed up with (username and password, or Google).\n\nIf it still doesn't work, email hello@mentora.ph with your name and the email address on your account, and the team will help you get back in.",
            'questions' => ['i cant sign in', 'cant log in', 'cannot login', 'forgot password', 'forgot my password', 'reset password', 'locked out', 'my account is not working', 'login not working', 'i cant access my account', 'password'],
        ],
        'contact' => [
            'title' => 'Contact Mentora',
            'ask' => 'How do I contact Mentora?',
            'answer' => "You can reach the Mentora team at hello@mentora.ph.\n\nInclude your name and a short description of what you need, so the team can help you quickly.",
            'questions' => ['contact', 'email', 'how to contact you', 'customer service', 'phone number', 'contact number', 'facebook page', 'support', 'help', 'i have a problem', 'i have a concern', 'reach you'],
        ],
    ],
];
